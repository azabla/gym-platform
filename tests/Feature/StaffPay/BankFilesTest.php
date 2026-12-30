<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Banks\PayForOneBank;
use App\Domains\Payroll\Banks\PayToSend;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\BankFileStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Events\StaffPaid;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Payroll\Models\BankFileLine;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayAccount;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\PaidHow;
use App\Domains\Shared\Money\Money;
use App\Reports\BankFileReport;
use App\Reports\Csv;
use App\Reports\Excel;
use App\Reports\MoneyLogText;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * Files to pay staff through their banks (ADR 0086). Hana and Dawit are paid
 * to the same bank, and Sara to another one that isn't in the list.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa', 'slug' => 'demo-gym']));
    ExpenseCategory::startListFor($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->november = CarbonImmutable::parse('2026-11-01');
    // Each paid 8,000 birr for November and approved, with an account unless it is null.
    $this->person = function (string $name, ?string $number, Bank $bank = Bank::Cbe, ?string $otherBank = null, ?Branch $branch = null): Staff {
        $person = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
        $person->user->update(['name' => $name]);
        $person->assignToBranches($branch ?? $this->main);
        PayTerms::setFor($person, PayBasis::Monthly, Money::of('8,000'), $this->november, false, false, $this->owner);
        MonthPay::approve($person, $this->november, Money::of('8,000'), false, $this->owner);

        if ($number !== null) {
            PayAccount::enter($person, $bank, $otherBank, $name, $number, $this->owner);
        }

        return $person;
    };
    $this->hana = ($this->person)('Hana Girma', '1000123456789');
    $this->dawit = ($this->person)('Dawit Bekele', '0012345678901');
    $this->sara = ($this->person)('Sara Ali', '555555555', Bank::Other, 'Omo Bank');
    $this->payOf = fn (Staff $person): MonthPay => MonthPay::query()->where('staff_id', $person->id)->sole();
    $this->makeAll = fn (?Staff $by = null): array => BankFile::makeAll($this->gym, $this->november, $by ?? $this->owner);
    $this->transfer = fn (): PaidHow => PaidHow::of($this->gym, $this->gym->today(), PaymentMethod::BankTransfer, 'FT-1');
    $this->refusal = function (Closure $try): string {
        try {
            $try();
        } catch (PayRefused $refusal) {
            return $refusal->getMessage();
        }

        return 'not refused';
    };
    $this->inAFile = 'This pay is in a bank file. Mark the file paid, or cancel it if it wasn\'t sent.';
});

it('sorts approved pay by bank, and says who is left out and why', function () {
    ($this->person)('Abel', null);
    $waiting = ($this->person)('Biruk', null);
    PayAccount::enter($waiting, Bank::Cbe, null, 'Biruk', '999999999', $waiting);
    // An account changed since: the one in use still counts.
    PayAccount::enter($this->hana, Bank::Awash, null, 'Hana Girma', '777777777', $this->hana);
    $notApproved = Staff::factory()->for($this->gym)->create();
    PayTerms::setFor($notApproved, PayBasis::Monthly, Money::of('5,000'), $this->november, false, false, $this->owner);

    $toSend = PayToSend::in($this->gym, $this->november, $this->owner);
    expect(array_map(fn (PayForOneBank $one): string => $one->bankName().' '.count($one->transfers).' '.$one->total()->toDecimal(), $toSend->banks))
        ->toBe(['Commercial Bank of Ethiopia 2 16000.00', 'Omo Bank 1 8000.00'])
        ->and(array_map(fn (array $one): string => $one['staff']->user->name.': '.$one['why']->value, $toSend->leftOut))
        ->toBe(['Abel: no_account', 'Biruk: account_waiting']);

    ($this->makeAll)();
    expect(PayToSend::in($this->gym, $this->november, $this->owner)->banks)->toBe([])
        ->and(($this->refusal)(fn () => ($this->makeAll)()))->toBe('Nobody\'s approved pay can go in a bank file now.');
});

it('keeps each account as it was when the file was made', function () {
    [$cbe, $omo] = ($this->makeAll)();
    PayAccount::enter($this->hana, Bank::Awash, null, 'Hana G', '777777777', $this->owner);

    expect($cbe->lines->map(fn (BankFileLine $line): string => "{$line->holder_name} {$line->number}")->all())->toBe(['Dawit Bekele 0012345678901', 'Hana Girma 1000123456789'])
        ->and($omo->bankName())->toBe('Omo Bank')
        ->and($cbe->status())->toBe(BankFileStatus::Open)
        ->and((string) DB::table('bank_file_lines')->get()->toJson())->not->toContain('1000123456789')
        ->and($cbe->toJson())->not->toContain('1000123456789');
});

it('writes long numbers and those starting with zeros whole, for Excel and as CSV', function () {
    [$cbe] = ($this->makeAll)();
    $report = new BankFileReport($this->gym, $cbe);
    expect($report->filename())->toBe("demo-gym-salaries-commercial-bank-of-ethiopia-2026-11-{$cbe->id}.csv");

    $rows = [
        ['1', 'Dawit Bekele', 'Commercial Bank of Ethiopia', '0012345678901', '8000.00', 'ETB', 'Salary Nov 2026'],
        ['2', 'Hana Girma', 'Commercial Bank of Ethiopia', '1000123456789', '8000.00', 'ETB', 'Salary Nov 2026'],
    ];
    expect(iterator_to_array($report->rows(), false))->toBe($rows)
        ->and(Csv::text($report->headings(), $report->rows()))->toContain('0012345678901,8000.00,ETB');

    $path = (string) tempnam(sys_get_temp_dir(), 'excel');
    Excel::write($report, $path, ['Amount']);
    $zip = new ZipArchive;
    $zip->open($path);
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    unlink($path);
    // Text is written as text, and only the amount as a number.
    expect($sheet)->toMatch('/<c [^>]*t="inlineStr"[^>]*><is><t>0012345678901<\/t>/')
        ->toMatch('/<c (?![^>]*t="inlineStr")[^>]*><v>8000<\/v>/')
        // Wide enough to see a whole account number.
        ->toMatch('/<col min="4" max="4" width="1[5-9]/')
        ->not->toContain('<f>');
});

it('never lets anyone in an open file be paid another way, sent back or put in another file', function () {
    ($this->makeAll)();
    $pay = ($this->payOf)($this->hana);

    expect(($this->refusal)(fn () => $pay->markPaid(($this->transfer)(), $this->owner)))->toBe($this->inAFile)
        ->and(($this->refusal)(fn () => $pay->sendBack($this->owner, 'Wrong bonus')))->toBe($this->inAFile);

    $second = BankFileLine::query()->where('month_pay_id', $pay->id)->sole()->replicate();
    expect(fn () => DB::transaction(fn () => $second->save()))->toThrow(UniqueConstraintViolationException::class);
});

it('lets everyone go when it is cancelled, and forgets the numbers', function () {
    [$cbe] = ($this->makeAll)();
    $cbe->cancel($this->owner);

    expect($cbe->status())->toBe(BankFileStatus::Cancelled)
        ->and($cbe->lines->pluck('number')->all())->toBe([null, null])
        ->and($cbe->lines->pluck('last_four')->all())->toBe(['8901', '6789'])
        ->and($cbe->total()->toDecimal())->toBe('16000.00')
        ->and(($this->refusal)(fn () => $cbe->cancel($this->owner)))->toBe('This bank file is already marked paid or cancelled.')
        ->and(($this->refusal)(fn () => $cbe->recordDownload($this->owner)))->toBe('This bank file is already marked paid or cancelled.');

    ($this->payOf)($this->hana)->markPaid(($this->transfer)(), $this->owner);
    [$next] = ($this->makeAll)();
    expect($next->lines->pluck('holder_name')->all())->toBe(['Dawit Bekele']);
});

it('marks everyone paid by bank transfer once the bank paid, except failed transfers', function () {
    Event::fake([StaffPaid::class]);
    [$cbe] = ($this->makeAll)();
    $failed = $cbe->lines->firstWhere('holder_name', 'Dawit Bekele');
    $today = $this->gym->today();

    expect(($this->refusal)(fn () => $cbe->markPaid($today, null, $cbe->lines->modelKeys(), $this->owner)))->toBe('Nobody is ticked. If the bank paid nobody, cancel the file instead.')
        ->and(($this->refusal)(fn () => $cbe->markPaid($today->addDay(), null, [], $this->owner)))->not->toBe('not refused')
        ->and($cbe->refresh()->status())->toBe(BankFileStatus::Open);

    $cbe->markPaid($today->subDay(), 'FT-77', [$failed->id], $this->owner);
    $hana = ($this->payOf)($this->hana);
    expect($cbe->status())->toBe(BankFileStatus::Paid)
        ->and($cbe->lines->pluck('number')->all())->toBe([null, null])
        ->and([$hana->paid_method, $hana->paid_reference, $hana->paid_on?->toDateString()])->toBe([PaymentMethod::BankTransfer, 'FT-77', '2026-12-01'])
        ->and(Expense::query()->whereKey($hana->expense_id)->sole()->amount->toDecimal())->toBe('8000.00')
        ->and(($this->payOf)($this->dawit)->paid_at)->toBeNull()
        ->and(MoneyLogText::of(ActivityRecord::query()->where('action', ActivityAction::BankFilePaid)->sole()))
        ->toBe('File for Commercial Bank of Ethiopia with pay for Nov 2026 marked paid, 1 person: 8,000.00 ETB · 1 transfer failed')
        ->and(($this->refusal)(fn () => $cbe->markPaid($today, null, [], $this->owner)))->toBe('This bank file is already marked paid or cancelled.')
        ->and(($this->refusal)(fn () => $cbe->cancel($this->owner)))->toBe('This bank file is already marked paid or cancelled.');
    Event::assertDispatchedTimes(StaffPaid::class, 1);

    // The failed one goes in the next file, and so does a payment undone.
    [$next] = ($this->makeAll)();
    expect($next->lines->pluck('holder_name')->all())->toBe(['Dawit Bekele']);
    $hana->undoPayment($this->owner, 'It bounced');
    [$last] = ($this->makeAll)();
    expect($last->lines->pluck('holder_name')->all())->toBe(['Hana Girma']);
});

it('has only the people whose pay the accountant sees, and shows them only such files', function () {
    ($this->person)('Meron', '888888888', branch: $this->bole);
    $accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant]);
    $accountant->assignToBranches($this->main);

    $theirs = ($this->makeAll)($accountant);
    expect(BankFileLine::query()->pluck('holder_name')->all())->not->toContain('Meron');

    [$ofBole] = ($this->makeAll)();
    expect($ofBole->lines->pluck('holder_name')->all())->toBe(['Meron'])
        ->and(BankFile::query()->seenBy($accountant)->pluck('id')->sort()->values()->all())->toBe(array_map(fn (BankFile $file): int => $file->id, $theirs))
        ->and(BankFile::query()->seenBy($this->owner)->count())->toBe(3);
});

it('is written in the money log, downloads too, with no names or numbers', function () {
    [$cbe] = ($this->makeAll)();
    $cbe->recordDownload($this->owner);
    $cbe->cancel($this->owner);

    $records = ActivityRecord::query()->where('action', 'like', 'bank_file%')->orderBy('id')->get();
    expect($records->map(MoneyLogText::of(...))->all())->toBe([
        'File for Commercial Bank of Ethiopia with the pay of 2 people for Nov 2026: 16,000.00 ETB',
        'File for Omo Bank with the pay of 1 person for Nov 2026: 8,000.00 ETB',
        'File for Commercial Bank of Ethiopia with pay for Nov 2026 downloaded: 16,000.00 ETB',
        'File for Commercial Bank of Ethiopia with pay for Nov 2026 cancelled: 16,000.00 ETB',
    ])->and($records->every(fn (ActivityRecord $record): bool => in_array($record->action, ActivityAction::aboutStaffPay(), true)))->toBeTrue();
});

it('forgets whose accounts they were when a closed gym is erased', function () {
    ($this->makeAll)();
    $this->gym->close(User::factory()->create(['is_platform_admin' => true]), 'Closing');
    $this->travelTo(CarbonImmutable::now()->addDays(Organization::DAYS_UNTIL_ERASED + 1));
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    $lines = DB::table('bank_file_lines')->get();
    expect($lines)->toHaveCount(3)
        ->and($lines->every(fn (stdClass $line): bool => $line->holder_name === '' && $line->number === null && $line->last_four === ''))->toBeTrue();
});

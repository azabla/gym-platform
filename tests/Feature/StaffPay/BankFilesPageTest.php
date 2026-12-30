<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\BankFileStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayAccount;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\BankFiles;
use App\Filament\Staff\Pages\StaffPay;
use App\Filament\Staff\Pages\StaffPayMonth;
use App\Filament\Staff\PanelUser;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * Making and using the files to pay staff through their banks, in the staff
 * panel (ADR 0086).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    Branch::factory()->for($this->gym)->create();
    $this->owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $this->november = CarbonImmutable::parse('2026-11-01');
    [$this->hana, $this->dawit, $this->sara] = Staff::factory()->for($this->gym)->count(3)->create(['role' => StaffRole::Receptionist])->all();

    foreach ([[$this->hana, 'Hana Girma', '1000123456789'], [$this->dawit, 'Dawit Bekele', '1000987654321'], [$this->sara, 'Sara Ali', null]] as [$person, $name, $number]) {
        $person->user->update(['name' => $name]);
        PayTerms::setFor($person, PayBasis::Monthly, Money::of('8,000'), $this->november, false, false, $this->owner);
        MonthPay::approve($person, $this->november, Money::of('8,000'), false, $this->owner);

        if ($number !== null) {
            PayAccount::enter($person, Bank::Cbe, null, $name, $number, $this->owner);
        }
    }

    $this->list = fn (): Testable => Livewire::test(StaffPay::class)->filterTable('month', '2026-11');
    $this->file = fn (): BankFile => BankFile::makeAll($this->gym, $this->november, $this->owner)[0];
});

it('shows what goes in each file before making them', function () {
    ($this->list)()
        ->assertActionHidden('bankFiles')
        ->mountAction('makeBankFiles')
        ->assertMountedActionModalSee(['Commercial Bank of Ethiopia: 2 people, 16,000.00 ETB', 'Sara Ali: no bank account'])
        ->callMountedAction()
        ->assertRedirect(BankFiles::getUrl());

    expect(BankFile::query()->sole()->lines)->toHaveCount(2);

    ($this->list)()->mountAction('makeBankFiles')
        ->assertMountedActionModalSee('Nobody\'s approved pay can go in a bank file now.')
        ->assertMountedActionModalDontSee('Make them');

    // Only Sara can still be paid on their own.
    ($this->list)()
        ->assertSee('In a bank file')
        ->assertActionVisible('bankFiles')
        ->assertTableActionHidden('markPaid', $this->hana)
        ->assertTableActionVisible('markPaid', $this->sara);
    Livewire::withQueryParams(['person' => $this->hana->id, 'month' => '2026-11'])->test(StaffPayMonth::class)
        ->assertSee('Mark the file paid once the bank sent it')
        ->assertActionHidden('markPaid')
        ->assertActionHidden('sendBack');
});

it('downloads a file while it is open, and logs it', function () {
    $file = ($this->file)();
    $name = "salaries-commercial-bank-of-ethiopia-2026-11-{$file->id}";

    Livewire::test(BankFiles::class)->callTableAction('excel', $file)->assertFileDownloaded("{$this->gym->slug}-{$name}.xlsx");
    Livewire::test(BankFiles::class)->callTableAction('csv', $file)->assertFileDownloaded("{$this->gym->slug}-{$name}.csv");
    expect(ActivityRecord::query()->where('action', ActivityAction::BankFileDownloaded)->count())->toBe(2);
});

it('shows who is in a file with only the last digits, and cancels it', function () {
    $file = ($this->file)();

    Livewire::test(BankFiles::class)
        ->mountTableAction('people', $file)
        ->assertMountedActionModalSee(['Hana Girma: 8,000.00 ETB to the account ending 6789'])
        ->assertMountedActionModalDontSee('1000123456789')
        ->unmountAction()
        ->callTableAction('cancelFile', $file)
        ->assertTableActionHidden('excel', $file)
        ->assertTableActionHidden('csv', $file)
        ->assertTableActionHidden('cancelFile', $file)
        ->filterTable('status', 'open')
        ->assertCanNotSeeTableRecords([$file]);
    expect($file->refresh()->status())->toBe(BankFileStatus::Cancelled);
});

it('marks a file paid, leaving out whoever\'s transfer failed', function () {
    $file = ($this->file)();
    $hanas = $file->lines->firstWhere('holder_name', 'Hana Girma');

    Livewire::test(BankFiles::class)
        ->callTableAction('markFilePaid', $file, ['paid' => [], 'paid_on' => '2026-12-02'])
        ->assertNotified('Nobody is ticked. If the bank paid nobody, cancel the file instead.')
        ->unmountAction()
        ->callTableAction('markFilePaid', $file, ['paid' => [$hanas->id], 'paid_on' => '2026-12-01', 'reference' => 'FT-1'])
        ->assertHasNoFormErrors()
        ->assertNotified('Marked paid: 1 person.')
        ->assertTableActionHidden('markFilePaid', $file)
        ->assertSee('1 not paid by it')
        ->mountTableAction('people', $file)
        ->assertMountedActionModalSee('Dawit Bekele: 8,000.00 ETB to the account ending 4321 · not paid by it');

    ($this->list)()->assertTableActionVisible('markPaid', $this->dawit)->assertTableActionHidden('markPaid', $this->hana);
});

it('can still be finished long after the gym stopped using staff pay', function () {
    $file = ($this->file)();
    HiddenFeature::setTo($this->gym, [Feature::StaffPay], $this->owner);
    $this->travelTo(CarbonImmutable::parse('2027-03-02 10:00', 'Africa/Addis_Ababa'));

    Livewire::test(BankFiles::class)
        ->callTableAction('markFilePaid', $file, ['paid' => $file->lines->modelKeys(), 'paid_on' => '2027-03-02'])
        ->assertNotified('Marked paid: 2 people.');
});

it('is closed to managers, and to an accountant for people they don\'t cover', function () {
    $file = ($this->file)();
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager, 'works_at_all_branches' => true]);
    app(CurrentStaff::class)->set($manager);
    $this->actingAs(PanelUser::query()->findOrFail($manager->user_id), 'staff_panel');
    expect(BankFiles::canAccess())->toBeFalse();

    $accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant]);
    $accountant->assignToBranches(Branch::factory()->for($this->gym)->create());
    $this->hana->assignToBranches(Branch::query()->firstOrFail());
    app(CurrentStaff::class)->set($accountant);
    $this->actingAs(PanelUser::query()->findOrFail($accountant->user_id), 'staff_panel');
    Livewire::test(BankFiles::class)->assertCanNotSeeTableRecords([$file]);
    expect(BankFiles::exist())->toBeFalse();
});

<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Pages\Inbox;
use App\Filament\Staff\Pages\MyNotifications;
use App\Filament\Staff\Pages\MyPay;
use App\Filament\Staff\Pages\StaffPay;
use App\Filament\Staff\PanelUser;
use App\Notifications\AdvanceGivenToYou;
use App\Notifications\MessageText;
use App\Notifications\PayWaitsForYou;
use App\Notifications\StaffNotification;
use App\Notifications\YourPaymentWasUndone;
use App\Notifications\YouWerePaid;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * What follows from staff pay (ADR 0080): who is told and what the message
 * says, and what a closed gym forgets.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    ExpenseCategory::startListFor($this->gym);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->partner = Staff::factory()->for($this->gym)->owner()->create();
    $this->accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant]);
    $this->accountant->user->update(['name' => 'Sara']);
    [$this->hana, $this->dawit] = Staff::factory()->for($this->gym)->count(2)->create(['role' => StaffRole::Receptionist])->all();
    $this->november = CarbonImmutable::parse('2026-11-01');

    foreach ([$this->hana, $this->dawit, $this->owner] as $person) {
        PayTerms::setFor($person, PayBasis::Monthly, Money::of('8,000'), $this->november, true, true, $this->owner);
    }

    $this->how = fn (string $reference = 'FT26335XYZ'): PaidHow => PaidHow::of($this->gym, CarbonImmutable::parse('2026-12-01'), PaymentMethod::BankTransfer, $reference);
    $this->approve = fn (Staff $staff): MonthPay => MonthPay::approve($staff, $this->november, app(PaySheets::class)->for($staff, $this->november, CarbonImmutable::now())->net(), true, $this->owner);
    // What someone was told, in English, as their inbox and as a text.
    $this->told = fn (Staff $staff, string $class, string $part = 'body', string $language = 'en'): array => Notification::sent($staff, $class)
        ->map(fn (StaffNotification $message): string => MessageText::forStaff($message->databaseType($staff), $part, [...$message->toArray($staff)['details'], 'gym' => 'Demo Gym'], $language))->values()->all();
});

it('tells the owners that a month waits for them, once until none of it does', function () {
    Notification::fake();

    MonthPay::send($this->hana, $this->november, $this->accountant);
    MonthPay::send($this->hana, $this->november, $this->accountant);
    MonthPay::send($this->dawit, $this->november, $this->accountant);

    $sent = 'Sara sent staff pay for Nov 2026 for you to approve.';
    expect(($this->told)($this->owner, PayWaitsForYou::class))->toBe([$sent])
        ->and(($this->told)($this->partner, PayWaitsForYou::class))->toBe([$sent])
        ->and(($this->told)($this->owner, PayWaitsForYou::class, 'body', 'am'))->toBe(['Sara የኖቬምበር 2026 የሰራተኞች ደመወዝ እንዲያጸድቁ ልከዋል።']);
    Notification::assertNotSentTo([$this->accountant, $this->hana, $this->dawit], PayWaitsForYou::class);

    ($this->approve)($this->hana);
    ($this->approve)($this->dawit)->sendBack($this->owner, 'Two shifts are missing');
    MonthPay::send($this->dawit, $this->november, $this->accountant);

    expect(($this->told)($this->owner, PayWaitsForYou::class))->toHaveCount(2);
});

it('doesn\'t tell an owner of what they sent themselves', function () {
    Notification::fake();

    MonthPay::send($this->hana, $this->november, $this->owner);

    Notification::assertNotSentTo($this->owner, PayWaitsForYou::class);
    Notification::assertSentTo($this->partner, PayWaitsForYou::class);
});

it('tells someone they were paid and given an advance, never how much', function () {
    Notification::fake();

    SalaryAdvance::give($this->hana, Money::of('2,000'), 2, ($this->how)(), $this->owner, 'School fees');
    ($this->approve)($this->hana)->markPaid(($this->how)(), $this->accountant);

    expect(($this->told)($this->hana, YouWerePaid::class))->toBe(['You were paid for Nov 2026. Your payslip is under My pay.'])
        ->and(($this->told)($this->hana, YouWerePaid::class, 'sms'))->toBe(['Demo Gym: you were paid for Nov 2026. Your payslip is under My pay in the panel.'])
        ->and(($this->told)($this->hana, AdvanceGivenToYou::class))->toBe(['You were given an advance on your salary. It comes off your pay from Dec 2026.']);

    foreach ([YouWerePaid::class, AdvanceGivenToYou::class] as $class) {
        $message = Notification::sent($this->hana, $class)->sole();
        expect(json_encode($message->toArray($this->hana)))->not->toContain('000')->not->toContain('School')->not->toContain('FT26335XYZ');
    }
    Notification::assertNotSentTo([$this->owner, $this->accountant, $this->dawit], YouWerePaid::class);
});

it('tells someone their pay was marked paid by mistake, never how much or why, unless they undid it', function () {
    Notification::fake();
    $pay = ($this->approve)($this->hana);
    $pay->markPaid(($this->how)(), $this->accountant);
    $own = ($this->approve)($this->owner);
    $own->markPaid(($this->how)('FT26335ABC'), $this->accountant);

    $pay->undoPayment($this->accountant, 'Sent to the wrong account');
    $own->undoPayment($this->owner, 'Not sent yet');

    expect(($this->told)($this->hana, YourPaymentWasUndone::class))->toBe(['Your pay for Nov 2026 was marked paid by mistake. It still waits to be paid, and you will be told when it is.'])
        ->and(($this->told)($this->hana, YourPaymentWasUndone::class, 'sms', 'am'))->toBe(['Demo Gym፦ የኖቬምበር 2026 ደመወዝዎ እንደተከፈለ የተመዘገበው በስህተት ነው። ገና አልተከፈለም፤ ሲከፈል መልዕክት ይደርስዎታል።'])
        ->and(json_encode(Notification::sent($this->hana, YourPaymentWasUndone::class)->sole()->toArray($this->hana)))->not->toContain('000')->not->toContain('wrong');
    Notification::assertNotSentTo([$this->owner, $this->accountant, $this->dawit], YourPaymentWasUndone::class);
});

it('says only that the payslip is ready when nothing was left to pay', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Africa/Addis_Ababa'));
    SalaryAdvance::give($this->hana, Money::of('8,000'), 1, PaidHow::of($this->gym, CarbonImmutable::parse('2026-11-10'), PaymentMethod::Cash, null), $this->owner);
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    MonthPay::acceptAll($this->hana, $this->november, $this->owner);

    ($this->approve)($this->hana)->markPaid(($this->how)(), $this->owner);

    expect(($this->told)($this->hana, YouWerePaid::class))->toBe(['Your payslip for Nov 2026 is ready, under My pay.']);
});

it('tells nobody of what they did themselves, nor someone archived', function () {
    Notification::fake();
    ($this->approve)($this->owner)->markPaid(($this->how)(), $this->owner);
    $pay = ($this->approve)($this->hana);
    $this->hana->archive();
    $pay->markPaid(($this->how)(), $this->owner);

    Notification::assertNotSentTo([$this->owner, $this->hana], YouWerePaid::class);
});

it('says nothing while the gym is paused', function () {
    $pay = ($this->approve)($this->hana);
    $this->gym->suspend(User::factory()->create(['is_platform_admin' => true]), 'Unpaid');

    expect(YouWerePaid::for($pay)->shouldSend($this->hana, 'database'))->toBeFalse();
});

it('opens the month from an owner\'s inbox, and their own pay from anyone\'s', function () {
    MonthPay::send($this->hana, $this->november, $this->accountant);
    ($this->approve)($this->hana)->markPaid(($this->how)(), $this->owner);
    $signIn = function (Staff $staff): void {
        app(CurrentStaff::class)->set($staff);
        $this->actingAs(PanelUser::query()->findOrFail($staff->user_id), 'staff_panel');
    };
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    $signIn($this->owner);
    Livewire::test(Inbox::class)
        ->assertSee('Staff pay to approve')
        ->callTableAction('open', $this->owner->notifications()->firstOrFail())
        ->assertRedirect(StaffPay::getUrl(['filters' => ['month' => ['value' => '2026-11']]]));
    Livewire::withQueryParams(['filters' => ['month' => ['value' => '2026-11']]])->test(StaffPay::class)
        ->assertSet('tableFilters.month.value', '2026-11')
        ->assertTableActionHidden('approvePay', $this->hana);
    Livewire::withQueryParams([])->test(StaffPay::class)->assertTableActionVisible('approvePay', $this->hana);
    Livewire::test(MyNotifications::class)->assertSee('Staff pay waits for you to approve it');

    $signIn($this->hana);
    Livewire::test(Inbox::class)
        ->assertSee('Your pay for Nov 2026')
        ->callTableAction('open', $this->hana->notifications()->firstOrFail())
        ->assertRedirect(MyPay::getUrl());
    Livewire::test(MyNotifications::class)->assertSee('You were paid, or given an advance on your salary.');
});

it('forgets why staff got more or less, and what it was sent with, when a closed gym is erased', function () {
    MonthPay::addLine($this->hana, $this->november, PayLineKind::Deduction, Money::of('300'), 'Hana broke a mirror', true, $this->owner);
    ($this->approve)($this->hana)->markPaid(($this->how)(), $this->owner);
    SalaryAdvance::give($this->hana, Money::of('1,000'), 1, ($this->how)('FT-1'), $this->owner, 'For the hospital');
    SalaryAdvance::give($this->hana, Money::of('500'), 1, ($this->how)('FT-2'), $this->owner)->cancel($this->owner, 'Hana gave it back');

    $this->gym->close(User::factory()->create(['is_platform_admin' => true]), 'Closing');
    $this->travelTo(CarbonImmutable::now()->addDays(Organization::DAYS_UNTIL_ERASED + 1));
    $this->artisan('gyms:erase-closed')->assertSuccessful();

    expect(DB::table('month_pay_lines')->whereNotNull('note')->distinct()->pluck('note')->all())->toBe([''])
        ->and(DB::table('month_pays')->whereNotNull('paid_reference')->count())->toBe(0)
        ->and(DB::table('salary_advances')->whereNotNull('reference')->orWhereNotNull('note')->count())->toBe(0)
        ->and(DB::table('salary_advances')->orderBy('id')->pluck('cancel_reason')->all())->toBe([null, ''])
        ->and((int) DB::table('salary_advances')->sum('amount_minor'))->toBe(150000);
});

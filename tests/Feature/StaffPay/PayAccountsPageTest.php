<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\PayAccountStatus;
use App\Domains\Payroll\Models\PayAccount;
use App\Filament\Staff\Pages\MyPay;
use App\Filament\Staff\Pages\PayAccounts;
use App\Filament\Staff\Pages\StaffPay;
use App\Filament\Staff\PanelUser;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Livewire\Livewire;

/*
 * The bank accounts staff are paid to, in the staff panel (ADR 0086).
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-02 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->other = Branch::factory()->for($this->gym)->create(['name' => 'Other']);
    $this->owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    [$this->hana, $this->dawit] = Staff::factory()->for($this->gym)->count(2)->create(['role' => StaffRole::Receptionist, 'works_at_all_branches' => false])->all();
    $this->hana->branches()->attach($this->main, ['organization_id' => $this->gym->id]);
    $this->dawit->branches()->attach($this->other, ['organization_id' => $this->gym->id]);
    $this->signIn = function (Staff $staff): void {
        app(CurrentStaff::class)->set($staff);
        $this->actingAs(PanelUser::query()->findOrFail($staff->user_id), 'staff_panel');
    };
    $this->enter = fn (string $number, ?Staff $person = null): PayAccount => PayAccount::enter($person ?? $this->hana, Bank::Dashen, null, 'Hana Girma', $number, $person ?? $this->hana);
});

it('lets someone enter their own under My pay, and see where it stands', function () {
    ($this->signIn)($this->hana);
    $enter = TestAction::make('enterPayAccount')->schemaComponent('account');

    Livewire::test(MyPay::class)
        ->callAction($enter, ['bank' => 'dashen', 'holder_name' => 'Hana Girma', 'number' => '5012345678901', 'number_again' => '5012345678902'])
        ->assertHasFormErrors(['number_again'])
        ->unmountAction()
        ->callAction($enter, ['bank' => 'other', 'other_bank' => 'Omo Bank', 'holder_name' => 'Hana Girma', 'number' => '5012345678901', 'number_again' => '5012345678901'])
        ->assertHasNoFormErrors()
        ->assertSee(['Waiting for an owner to confirm', '5012345678901', 'Omo Bank']);

    PayAccount::query()->sole()->refuse($this->owner, 'Another name');
    Livewire::test(MyPay::class)->assertSee('Another name')->assertDontSee('Waiting for an owner to confirm');
});

it('shows an owner what waits beside what is in use, to confirm or refuse', function () {
    ($this->enter)('1111111111')->confirm($this->owner);
    $new = ($this->enter)('2222222222');
    Livewire::test(StaffPay::class)->assertActionVisible('accounts')->assertSeeHtml('staff-pay/accounts');
    expect(PayAccounts::waiting())->toBe(1);

    Livewire::test(PayAccounts::class)
        ->assertSee(['1111111111', '2222222222', 'Dashen Bank'])
        ->assertTableActionHidden('confirm', $this->dawit)
        ->mountTableAction('confirm', $this->hana)
        ->assertMountedActionModalSee(['2222222222 at Dashen Bank, in the name of Hana Girma.', 'Now it goes to 1111111111 at Dashen Bank'])
        ->callMountedAction()
        ->assertDontSee('1111111111');
    expect($new->refresh()->status)->toBe(PayAccountStatus::InUse);

    ($this->enter)('3333333333');
    Livewire::test(PayAccounts::class)->callTableAction('refuse', $this->hana, ['reason' => 'Another name'])->assertHasNoFormErrors();
    expect(PayAccount::query()->where('status', PayAccountStatus::Refused)->value('refuse_reason'))->toBe('Another name');
});

it('doesn\'t confirm one entered while the owner looked at another', function () {
    ($this->enter)('1111111111');
    $page = Livewire::test(PayAccounts::class)->mountTableAction('confirm', $this->hana);
    ($this->enter)('2222222222');

    $page->callMountedAction()->assertNotified('This account no longer waits: it was changed or answered since. Look again.');
    expect(PayAccount::query()->sole()->status)->toBe(PayAccountStatus::Waiting);
});

it('filters by where an account stands', function () {
    ($this->enter)('1111111111');
    $page = Livewire::test(PayAccounts::class);

    $page->filterTable('account', 'waiting')->assertCanSeeTableRecords([$this->hana])->assertCanNotSeeTableRecords([$this->dawit]);
    $page->filterTable('account', 'none')->assertCanSeeTableRecords([$this->dawit])->assertCanNotSeeTableRecords([$this->hana]);
});

it('keeps the numbers from managers, and lets an accountant enter but not confirm one', function () {
    ($this->enter)('1111111111');
    $manager = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Manager, 'works_at_all_branches' => true]);
    ($this->signIn)($manager);
    expect(PayAccounts::canAccess())->toBeFalse();

    $accountant = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Accountant, 'works_at_all_branches' => false]);
    $accountant->branches()->attach($this->main, ['organization_id' => $this->gym->id]);
    ($this->signIn)($accountant);

    Livewire::test(PayAccounts::class)
        ->assertCanSeeTableRecords([$this->hana])
        ->assertCanNotSeeTableRecords([$this->dawit, $this->owner])
        ->assertTableActionHidden('confirm', $this->hana)
        ->assertTableActionHidden('refuse', $this->hana)
        ->assertTableActionHidden('removeAccount', $this->hana)
        ->callTableAction('enterPayAccount', $this->hana, ['bank' => 'awash', 'holder_name' => 'Hana Girma', 'number' => '4444444444', 'number_again' => '4444444444'])
        ->assertHasNoFormErrors();
    expect(PayAccount::query()->sole()->status)->toBe(PayAccountStatus::Waiting)->and(PayAccount::query()->sole()->last_four)->toBe('4444');
});

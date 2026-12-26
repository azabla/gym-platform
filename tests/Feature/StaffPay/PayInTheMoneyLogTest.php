<?php

declare(strict_types=1);

use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Activity\Pages\ListActivityRecords;
use App\Filament\Staff\Support\SupportAccess;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

/*
 * Who sees pay, and what the whole gym spent, in the money log (ADR 0080):
 * the panel, the staff API and the CSV alike.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $this->hana->user->update(['name' => 'Hana Girma']);
    $category = ExpenseCategory::factory()->for($this->gym)->create(['name' => 'Wages']);
    $spend = fn (string $amount, ?Branch $branch, string $payee): Expense => Expense::record($this->owner, $category, Money::of($amount), CarbonImmutable::parse('2026-12-17'), PaymentMethod::Cash, $branch, $payee);
    $spend('9,500', null, 'Hana Girma');
    $spend('300', $this->main, 'The plumber');
    PayTerms::setFor($this->hana, PayBasis::Monthly, Money::of('10,000'), CarbonImmutable::parse('2026-12-01'), false, false, $this->owner);

    // The lines each way of reading the log shows, newest first.
    $this->inTheApi = fn (): array => array_column($this->getJson(route('api.v1.organizations.money-log.index', ['organization' => 'demo-gym']))->assertOk()->json('data'), 'line');
    $this->inTheCsv = fn (): array => array_reverse(array_column(array_slice(csvRowsOf($this->get(route('api.v1.organizations.reports.money-log', ['organization' => 'demo-gym', 'from' => '2026-12-17', 'to' => '2026-12-17']))), 1), 4));
    $this->pay = 'Hana Girma\'s pay from 1 Dec 2026: 10,000.00 ETB a month';
    $this->plumber = 'Wages: 300.00 ETB by Cash, paid on 17 Dec 2026 · The plumber';
    $this->wholeGym = 'Wages: 9,500.00 ETB by Cash, paid on 17 Dec 2026 · Hana Girma';
});

it('shows owners and accountants pay and what the whole gym spent', function (StaffRole $role) {
    actingAsStaff($this->gym, $role);

    expect(($this->inTheApi)())->toBe([$this->pay, $this->plumber, $this->wholeGym])
        ->and(($this->inTheCsv)())->toBe([$this->pay, $this->plumber, $this->wholeGym]);
})->with(['owner' => StaffRole::Owner, 'accountant' => StaffRole::Accountant]);

it('keeps both from managers, everywhere the log is read', function () {
    actingAsStaff($this->gym, StaffRole::Manager);

    expect(($this->inTheApi)())->toBe([$this->plumber])
        ->and(($this->inTheCsv)())->toBe([$this->plumber]);

    actingAsStaffInPanel($this->gym, StaffRole::Manager);

    Livewire::test(ListActivityRecords::class)
        ->assertCanSeeTableRecords(ActivityRecord::query()->where('branch_id', $this->main->id)->get())
        // Names are in the Who filter, so what is told by its amounts.
        ->assertSee('300.00 ETB')
        ->assertDontSee(['9,500.00', '10,000.00', 'Staff pay set']);
});

it('shows an accountant of some branches only the pay they set themselves', function () {
    $accountant = actingAsStaff($this->gym, StaffRole::Accountant, $this->main);
    expect(($this->inTheApi)())->toBe([$this->plumber, $this->wholeGym]);

    $sara = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $sara->assignToBranches($this->main);
    PayTerms::setFor($sara, PayBasis::Sessions, null, CarbonImmutable::parse('2026-12-01'), false, false, $accountant);

    expect(($this->inTheApi)())->toBe([$sara->user->name.'\'s pay from 1 Dec 2026: for sessions only', $this->plumber, $this->wholeGym]);
});

it('keeps pay from a platform support visit, which otherwise sees the log as an owner', function () {
    $support = SupportAccess::staffFor(Staff::factory()->for($this->gym)->create()->user, $this->gym);

    expect(ActivityRecord::query()->seenBy($support)->count())->toBe(2)
        ->and(ActivityRecord::query()->seenBy($this->owner)->count())->toBe(3);
});

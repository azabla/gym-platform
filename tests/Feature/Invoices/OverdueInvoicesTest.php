<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Widgets\MoneyOverview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma', 'phone' => '0911 22 33 44']);
    $raise = fn (Branch $branch, string $price, string $dueOn): Invoice => Invoice::raise($owner, $this->hana, $branch, [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price' => Money::of($price)]], CarbonImmutable::parse($dueOn));

    // At Main: 300 due on the 12th, part paid, and 500 due on the 14th; one paid and one not due yet aren't overdue. At Bole: 200 due on the 13th.
    $this->partPaid = $raise($this->main, '300', '2026-12-12');
    Payment::receive($this->partPaid, Money::of('100'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-10'), $owner);
    $this->unpaid = $raise($this->main, '500', '2026-12-14');
    $paid = $raise($this->main, '50', '2026-12-12');
    Payment::receive($paid, Money::of('50'), PaymentMethod::Cash, null, $this->main, CarbonImmutable::parse('2026-12-10'), $owner);
    $raise($this->main, '70', '2026-12-30');
    $this->atBole = $raise($this->bole, '200', '2026-12-13');

    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
});

it('counts overdue invoices and what is still owed on them on the dashboard, at the staff member\'s branches', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $this->getJson(route('api.v1.organizations.dashboard', ['organization' => 'demo-gym']))
        ->assertOk()
        ->assertJsonPath('data.money.overdue_invoices.count', 3)
        ->assertJsonPath('data.money.overdue_invoices.amount.formatted', Money::of('900')->format());

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $this->getJson(route('api.v1.organizations.dashboard', ['organization' => 'demo-gym']))
        ->assertJsonPath('data.money.overdue_invoices.count', 2)
        ->assertJsonPath('data.money.overdue_invoices.amount.formatted', Money::of('700')->format());

    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    Livewire::test(MoneyOverview::class)
        ->assertSee(['Overdue invoices', Money::of('700')->format(), 'Still owed on 2 invoices']);
});

it('lists overdue invoices in a CSV, the longest overdue first, for the roles that see money', function () {
    actingAsStaff($this->gym, StaffRole::Accountant);

    $rows = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/overdue-invoices')->assertOk());

    expect($rows)->toHaveCount(4)
        ->and($rows[0])->toBe(['Invoice', 'Member', 'Phone', 'Branch', 'Raised on', 'Due on', 'Days overdue', 'Total', 'Still owed', 'Currency', 'Repeating'])
        ->and($rows[1])->toBe([$this->partPaid->label(), 'Hana Girma', '+251911223344', 'Main', '2026-12-10', '2026-12-12', '4', '300.00', '200.00', 'ETB', 'no'])
        ->and(array_column($rows, 0))->toBe(['Invoice', $this->partPaid->label(), $this->atBole->label(), $this->unpaid->label()]);

    $rowsAtBole = csvRowsOf($this->get('/api/v1/organizations/demo-gym/reports/overdue-invoices?branch_id='.$this->bole->id)->assertOk());
    expect(array_column($rowsAtBole, 0))->toBe(['Invoice', $this->atBole->label()]);

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->getJson('/api/v1/organizations/demo-gym/reports/overdue-invoices')->assertForbidden();
});

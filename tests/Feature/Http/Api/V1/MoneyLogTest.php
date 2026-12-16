<?php

declare(strict_types=1);

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $log = function (string $at, ?Branch $branch, bool $flagged = false): void {
        $this->travelTo(CarbonImmutable::parse($at, 'Africa/Addis_Ababa'));
        Activity::record(ActivityAction::CashCounted, $branch ?? $this->main, $this->hana, $branch?->id, ['expected' => Money::of('900'), 'counted' => Money::of('850'), 'note' => 'Short.'], $flagged);
    };
    $log('2026-12-14 09:00', $this->main, flagged: true);
    $log('2026-12-15 09:00', $this->bole);
    $log('2026-12-16 09:00', null);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->url = fn (array $query = []): string => route('api.v1.organizations.money-log.index', ['organization' => 'demo-gym', ...$query]);
});

it('lists the money log newest first, each record in the panel\'s words with its details', function () {
    actingAsStaff($this->gym, StaffRole::Accountant);

    $this->getJson(($this->url)())
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.branch', null)
        ->assertJsonPath('data.2.branch.name', 'Main')
        ->assertJsonPath('data.2.action', 'cash_counted')
        ->assertJsonPath('data.2.action_label', 'Cash counted')
        ->assertJsonPath('data.2.line', 'Counted 850.00 ETB, should have had 900.00 ETB: Short.')
        ->assertJsonPath('data.2.flagged', true)
        ->assertJsonPath('data.2.details.counted', '850.00 ETB')
        ->assertJsonPath('data.2.staff.id', $this->hana->id);
});

it('filters by days, branch, staff, action and flagged', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->getJson(($this->url)(['from' => '2026-12-15', 'to' => '2026-12-15']))->assertJsonCount(1, 'data');
    $this->getJson(($this->url)(['branch_id' => $this->bole->id]))->assertJsonCount(2, 'data');
    $this->getJson(($this->url)(['flagged' => 1]))->assertJsonCount(1, 'data');
    $this->getJson(($this->url)(['staff_id' => $this->hana->id, 'action' => ['cash_counted']]))->assertJsonCount(3, 'data');
    $this->getJson(($this->url)(['action' => ['payment_voided']]))->assertJsonCount(0, 'data');
    $this->getJson(($this->url)(['action' => ['not_an_action']]))->assertUnprocessable();
});

it('keeps a manager to their branches and the gym-wide records, and the log from receptionists', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    $this->getJson(($this->url)())->assertOk()->assertJsonCount(2, 'data');
    $this->getJson(($this->url)(['branch_id' => $this->bole->id]))->assertUnprocessable();

    actingAsStaff($this->gym, StaffRole::Receptionist);
    $this->getJson(($this->url)())->assertForbidden();
});

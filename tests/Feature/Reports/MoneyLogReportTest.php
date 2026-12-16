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
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $this->hana = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    $log = function (string $at, ActivityAction $action, ?Branch $branch, array $details, bool $flagged = false, ?Staff $by = null): void {
        $this->travelTo(CarbonImmutable::parse($at, 'Africa/Addis_Ababa'));
        Activity::record($action, $branch ?? $this->main, $by ?? $this->hana, $branch?->id, $details, $flagged);
    };
    $log('2026-12-14 09:30', ActivityAction::CashFloatSet, null, ['branch' => 'Main', 'float' => Money::of('500'), 'was_float' => '0.00 ETB']);
    $log('2026-12-15 11:00', ActivityAction::CashCounted, $this->main, ['expected' => Money::of('1,800'), 'counted' => Money::of('1,750'), 'note' => 'Gave change twice.'], flagged: true);
    $log('2026-12-15 12:00', ActivityAction::CashCounted, $this->bole, ['expected' => Money::of('900'), 'counted' => Money::of('900')]);
    $log('2026-11-01 08:00', ActivityAction::CashCounted, $this->main, ['expected' => Money::of('100'), 'counted' => Money::of('100')]);
    $this->travelTo(CarbonImmutable::parse('2026-12-16 10:00', 'Africa/Addis_Ababa'));
    $this->url = fn (array $query = []): string => route('api.v1.organizations.reports.money-log', ['organization' => 'demo-gym', 'from' => '2026-12-01', 'to' => '2026-12-16', ...$query]);
});

it('downloads the money log of a period as a CSV file, oldest first, in the panel\'s words', function () {
    actingAsStaff($this->gym, StaffRole::Accountant);

    $response = $this->get(($this->url)())
        ->assertOk()
        ->assertDownload('demo-gym-money-log-2026-12-01-to-2026-12-16.csv');
    $rows = csvRowsOf($response);

    expect($rows[0])->toBe(['Done', 'Branch', 'Who', 'What', 'Line', 'Flagged', 'About', 'About id'])
        ->and(array_column(array_slice($rows, 1), 0))->toBe(['2026-12-14 09:30', '2026-12-15 11:00', '2026-12-15 12:00'])
        ->and($rows[1][1])->toBe('Whole gym')
        ->and($rows[1][4])->toBe('Opening float at Main changed from 0.00 ETB to 500.00 ETB')
        ->and($rows[2][4])->toBe('Counted 1,750.00 ETB, should have had 1,800.00 ETB: Gave change twice.')
        ->and($rows[2][5])->toBe('Yes');
});

it('filters by branch, action and flagged, and keeps a manager to their branches', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    expect(csvRowsOf($this->get(($this->url)(['flagged' => 1]))))->toHaveCount(2)
        ->and(csvRowsOf($this->get(($this->url)(['action' => ['cash_float_set']]))))->toHaveCount(2)
        ->and(csvRowsOf($this->get(($this->url)(['branch_id' => $this->bole->id]))))->toHaveCount(3, 'Bole\'s count and the gym-wide float');

    actingAsStaff($this->gym, StaffRole::Manager, $this->main);
    expect(array_column(array_slice(csvRowsOf($this->get(($this->url)())), 1), 1))->toBe(['Whole gym', 'Main']);
});

it('keeps the money log from receptionists and trainers', function (StaffRole $role) {
    actingAsStaff($this->gym, $role);

    $this->get(($this->url)())->assertForbidden();
})->with([
    'receptionist' => [StaffRole::Receptionist],
    'trainer' => [StaffRole::Trainer],
]);

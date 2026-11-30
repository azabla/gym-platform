<?php

declare(strict_types=1);

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Filament\Staff\Pages\DoorScreen;
use App\Filament\Staff\Resources\BranchClosures\Pages\ListBranchClosures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2027-01-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    actingAsOrganization($this->gym);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->bole = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
});

it('closes the chosen branches on the holidays ticked, skipping a day a branch is already closed', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    BranchClosure::schedule($owner, [$this->bole], CarbonImmutable::parse('2027-01-19'), CarbonImmutable::parse('2027-01-19'), 'Repairs');

    Livewire::test(ListBranchClosures::class)
        ->assertSee('Coming holidays: Timket (Epiphany)')
        ->callAction('addHolidays', [
            'holidays' => ['2027-01-19|timket', '2027-03-02|adwa'],
            'branch_ids' => [$this->main->id, $this->bole->id],
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('3 closures added.');

    expect(BranchClosure::query()->where('reason', 'Timket (Epiphany)')->pluck('branch_id')->all())->toBe([$this->main->id])
        ->and(BranchClosure::query()->where('reason', 'Adwa Victory Day')->count())->toBe(2)
        ->and(BranchClosure::query()->where('reason', 'Adwa Victory Day')->first()->isClosedAllDay())->toBeTrue();
});

it('opens other hours on a holiday when asked', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(ListBranchClosures::class)
        ->callAction('addHolidays', [
            'holidays' => ['2027-01-19|timket'],
            'branch_ids' => [$this->main->id],
            'special_hours' => true,
            'opens_at' => '06:00',
            'closes_at' => '12:00',
        ])
        ->assertHasNoActionErrors();

    expect(BranchClosure::query()->sole()->isClosedAllDay())->toBeFalse();
});

it('gives the holidays in the staff API, and tomorrow\'s on the door screen', function () {
    actingAsStaff($this->gym, StaffRole::Receptionist);

    $this->getJson('/api/v1/organizations/demo-gym/holidays?from=2027-01-01&to=2027-03-31')
        ->assertOk()
        ->assertJsonPath('data.0', ['holiday' => 'genna', 'name' => 'Genna (Christmas)', 'date' => '2027-01-07', 'ethiopian_date' => 'Tahsas 29 2019'])
        ->assertJsonPath('data.1.holiday', 'timket');

    $this->getJson('/api/v1/organizations/demo-gym/holidays?from=2027-01-01&to=2028-06-01')->assertUnprocessable();

    $this->travelTo(CarbonImmutable::parse('2027-01-18 10:00', 'Africa/Addis_Ababa'));
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(DoorScreen::class)->assertSee('Tomorrow: Timket (Epiphany)');
});

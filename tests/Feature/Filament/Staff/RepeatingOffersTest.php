<?php

declare(strict_types=1);

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Filament\Staff\Resources\RepeatingAnnouncements\Pages\CreateRepeatingAnnouncement;
use App\Filament\Staff\Resources\RepeatingAnnouncements\Pages\ListRepeatingAnnouncements;
use App\Filament\Staff\Resources\RepeatingOffers\Pages\CreateRepeatingOffer;
use App\Filament\Staff\Resources\RepeatingOffers\Pages\EditRepeatingOffer;
use App\Filament\Staff\Resources\RepeatingOffers\Pages\ListRepeatingOffers;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->audience = Audience::factory()->for($this->gym)->create(['name' => 'To win back']);
});

it('starts an offer repeating monthly to an audience, with its next run', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(CreateRepeatingOffer::class)
        ->fillForm([
            'audience_id' => $this->audience->id,
            'offer' => 'Come back', 'discount' => '25%', 'valid_days' => 10,
            'frequency' => 'monthly', 'day' => 1, 'time' => '09:00', 'starts_on' => '2026-12-15',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $repeating = RepeatingOffer::query()->sole();
    expect($repeating->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2027-01-01 09:00')
        ->and($repeating->valid_days)->toBe(10);

    Livewire::test(ListRepeatingOffers::class)
        ->assertCanSeeTableRecords([$repeating])
        ->assertTableColumnStateSet('repeats', 'Every month on day 1 at 09:00', $repeating)
        ->callTableAction('stop', $repeating);

    expect($repeating->fresh()->stopped_at)->not->toBeNull();
});

it('refuses a discount that doesn\'t read, and changes when it repeats', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(CreateRepeatingOffer::class)
        ->fillForm(['audience_id' => $this->audience->id, 'offer' => 'X', 'discount' => 'lots', 'valid_days' => 14, 'frequency' => 'weekly', 'day' => 3, 'time' => '09:00', 'starts_on' => '2026-12-15'])
        ->call('create')
        ->assertHasFormErrors(['discount']);

    $repeating = RepeatingOffer::factory()->for($this->gym)->create(['created_by_staff_id' => $owner->id, 'audience_id' => $this->audience->id]);
    Livewire::test(EditRepeatingOffer::class, ['record' => $repeating->getRouteKey()])
        ->fillForm(['frequency' => 'weekly', 'day' => 3, 'time' => '18:30'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($repeating->fresh()->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-16 18:30');
});

it('starts an announcement repeating weekly', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);

    Livewire::test(CreateRepeatingAnnouncement::class)
        ->fillForm(['audience_id' => $this->audience->id, 'title' => 'We miss you', 'body' => 'Come back.', 'frequency' => 'weekly', 'day' => 1, 'time' => '08:00', 'starts_on' => '2026-12-15'])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(RepeatingAnnouncement::query()->sole()->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-21 08:00');
});

it('shows a manager only their own repeats, and keeps them from receptionists', function () {
    $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $ownersRepeat = RepeatingOffer::factory()->for($this->gym)->create(['created_by_staff_id' => $owner->id, 'audience_id' => $this->audience->id]);
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $managersRepeat = RepeatingOffer::factory()->for($this->gym)->create(['created_by_staff_id' => $manager->id, 'audience_id' => $this->audience->id]);

    Livewire::test(ListRepeatingOffers::class)
        ->assertCanSeeTableRecords([$managersRepeat])
        ->assertCanNotSeeTableRecords([$ownersRepeat]);

    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);
    Livewire::test(ListRepeatingOffers::class)->assertForbidden();
    Livewire::test(ListRepeatingAnnouncements::class)->assertForbidden();
});

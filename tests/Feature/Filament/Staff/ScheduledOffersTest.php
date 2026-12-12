<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Filament\Staff\Actions\GiveOfferAction;
use App\Filament\Staff\Resources\Members\Pages\ListMembers;
use App\Filament\Staff\Resources\ScheduledOffers\Pages\EditScheduledOffer;
use App\Filament\Staff\Resources\ScheduledOffers\Pages\ListScheduledOffers;
use App\Filament\Staff\Resources\ScheduledOffers\Pages\ViewScheduledOffer;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create(['name' => 'Main']);
    $this->hana = Member::factory()->for($this->main, 'homeBranch')->create(['full_name' => 'Hana Girma']);
    $this->abebe = Member::factory()->for($this->main, 'homeBranch')->create();
});

function offerBy(Staff $staff, iterable $members, string $offer = 'Win back December'): ScheduledOffer
{
    return ScheduledOffer::schedule($staff, $members, CarbonImmutable::parse('2026-12-19 09:00', 'Africa/Addis_Ababa'), $offer, '20%', CarbonImmutable::parse('2027-01-18'));
}

it('schedules an offer from the members list instead of giving it now', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListMembers::class)
        ->selectTableRecords([$this->hana, $this->abebe])
        ->mountAction(TestAction::make(GiveOfferAction::class)->table()->bulk())
        ->fillForm(['offer' => 'Win back December', 'discount' => '20%', 'give_now' => false, 'send_at' => '2026-12-19 09:00:00'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Scheduled: 2 members get a code at 19 Dec 2026, 09:00.');

    $scheduled = ScheduledOffer::query()->sole();
    expect(PromoCode::query()->count())->toBe(0)
        ->and($scheduled->scheduled_by_staff_id)->toBe($owner->id)
        ->and($scheduled->send_at->utc()->toDateTimeString())->toBe('2026-12-19 06:00:00')
        ->and($scheduled->members()->count())->toBe(2);
});

it('refuses a time gone on the members list', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListMembers::class)
        ->selectTableRecords([$this->hana])
        ->mountAction(TestAction::make(GiveOfferAction::class)->table()->bulk())
        ->fillForm(['offer' => 'Late', 'discount' => '20%', 'give_now' => false, 'send_at' => '2026-12-12 08:00:00'])
        ->callMountedAction()
        ->assertNotified('Choose a time in the future, or give the offer now.');

    expect(ScheduledOffer::query()->count())->toBe(0);
});

it('lists a manager\'s own offers only, and owners every one', function () {
    $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $ownersOffer = offerBy($owner, [$this->hana], 'Owner\'s offer');
    $manager = actingAsStaffInPanel($this->gym, StaffRole::Manager, $this->main);
    $managersOffer = offerBy($manager, [$this->hana], 'Manager\'s offer');

    Livewire::test(ListScheduledOffers::class)
        ->assertCanSeeTableRecords([$managersOffer])
        ->assertCanNotSeeTableRecords([$ownersOffer]);

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(ListScheduledOffers::class)
        ->assertCanSeeTableRecords([$managersOffer, $ownersOffer])
        ->filterTable('status', ScheduledOfferStatus::Given->value)
        ->assertCountTableRecords(0);
});

it('changes a scheduled offer, cancels it, and changes nothing once it went', function () {
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $scheduled = offerBy($owner, [$this->hana, $this->abebe]);

    Livewire::test(EditScheduledOffer::class, ['record' => $scheduled->getRouteKey()])
        ->fillForm(['discount' => '500', 'ends_on' => '2026-12-18'])
        ->call('save')
        ->assertHasFormErrors(['ends_on']);

    Livewire::test(EditScheduledOffer::class, ['record' => $scheduled->getRouteKey()])
        ->fillForm(['discount' => '500', 'send_at' => '2026-12-20 09:00:00'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($scheduled->fresh()->discount)->toBe('500')
        ->and($scheduled->fresh()->givenOn()->toDateString())->toBe('2026-12-20');

    Livewire::test(ViewScheduledOffer::class, ['record' => $scheduled->getRouteKey()])
        ->assertSee('Hana Girma')
        ->callAction('cancel')
        ->assertNotified('Offer cancelled.');

    expect($scheduled->fresh()->status())->toBe(ScheduledOfferStatus::Cancelled);

    Livewire::test(ListScheduledOffers::class)
        ->assertTableActionHidden('edit', $scheduled)
        ->assertTableActionHidden('cancel', $scheduled);
});

it('keeps scheduled offers from receptionists', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Receptionist, $this->main);

    Livewire::test(ListScheduledOffers::class)->assertForbidden();
});

<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Notifications\MessageText;
use App\Notifications\OfferGivenToMembers;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $this->members = Member::factory()->count(2)->for($this->main, 'homeBranch')->create();
    $this->offer = ScheduledOffer::schedule(
        $this->owner,
        $this->members,
        CarbonImmutable::parse('2026-12-12 11:00', 'Africa/Addis_Ababa'),
        'Win back December',
        '20%',
        CarbonImmutable::parse('2027-01-11'),
    );
    app(CurrentOrganization::class)->clear();
});

it('gives due offers once, and leaves offers not due or cancelled', function () {
    $this->artisan('offers:give-due')->expectsOutput('Queued 0 due offers.')->assertSuccessful();

    $this->travelTo(CarbonImmutable::parse('2026-12-12 11:00', 'Africa/Addis_Ababa'));
    $this->artisan('offers:give-due')->expectsOutput('Queued 1 due offer.')->assertSuccessful();
    $this->artisan('offers:give-due')->expectsOutput('Queued 0 due offers.')->assertSuccessful();

    expect(PromoCode::query()->acrossOrganizations()->where('offer', 'Win back December')->count())->toBe(2)
        ->and($this->offer->fresh()->given_count)->toBe(2);

    $cancelled = ScheduledOffer::factory()->for($this->gym)->create(['send_at' => CarbonImmutable::now()->subMinute(), 'scheduled_by_staff_id' => $this->owner->id]);
    $cancelled->cancel();
    $this->artisan('offers:give-due')->expectsOutput('Queued 0 due offers.');
});

it('waits while the gym is paused, and gives the offer once it is resumed', function () {
    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', 'Africa/Addis_Ababa'));

    $this->artisan('offers:give-due')->expectsOutput('Queued 0 due offers.');

    $this->gym->forceFill(['suspended_at' => null])->save();
    $this->artisan('offers:give-due')->expectsOutput('Queued 1 due offer.');

    expect($this->offer->fresh()->given_count)->toBe(2);
});

it('tells the staff member who scheduled it how many got a code', function () {
    $this->members->first()->delete();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 11:00', 'Africa/Addis_Ababa'));

    $this->artisan('offers:give-due');

    Notification::assertSentTo($this->owner, OfferGivenToMembers::class, function (OfferGivenToMembers $message): bool {
        $stored = $message->toArray($this->owner);

        return $stored['data'] === ['scheduled_offer_id' => (string) $this->offer->id]
            && MessageText::forStaff('staff_offer_given', 'body', $stored['details'], 'en') === 'Win back December was given: 1 member got their own code, 1 skipped.'
            && $message->databaseType($this->owner) === 'staff_offer_given';
    });
});

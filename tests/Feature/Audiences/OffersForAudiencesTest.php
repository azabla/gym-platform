<?php

declare(strict_types=1);

use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\ScheduleForAudienceAction;
use App\Filament\Staff\Resources\ScheduledOffers\Pages\ListScheduledOffers;
use App\Notifications\MessageText;
use App\Notifications\OfferNotGiven;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $this->plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);
    $this->lapse = function (string $endsOn): Member {
        $member = Member::factory()->for($this->main, 'homeBranch')->create();
        Membership::factory()->for($member)->for($this->plan)->create(['starts_on' => CarbonImmutable::parse($endsOn)->subMonth()->toDateString(), 'ends_on' => $endsOn]);

        return $member;
    };
    $this->audience = Audience::named($this->owner, 'To win back', new AudienceRules(toWinBack: true));
    $this->saturday = CarbonImmutable::parse('2026-12-19 09:00', 'Africa/Addis_Ababa');
    $this->offerFor = fn (int $membersNow = 1): ScheduledOffer => ScheduledOffer::scheduleFor($this->owner, $this->audience, $membersNow, $this->saturday, 'Win back', '20%', CarbonImmutable::parse('2027-01-18'));
});

it('gives the offer to whoever is in the audience when it goes', function () {
    $lapsedLongAgo = ($this->lapse)('2026-10-31');
    $scheduled = ($this->offerFor)();
    $lapsedSince = ($this->lapse)('2026-11-15');
    app(CurrentOrganization::class)->clear();

    $this->travelTo($this->saturday->addMinute());
    $this->artisan('offers:give-due')->expectsOutput('Queued 1 due offer.');
    actingAsOrganization($this->gym);

    expect(PromoCode::query()->acrossOrganizations()->pluck('member_id')->sort()->values()->all())->toBe([$lapsedLongAgo->id, $lapsedSince->id])
        ->and($scheduled->fresh()->status())->toBe(ScheduledOfferStatus::Given)
        ->and($scheduled->fresh()->members()->count())->toBe(0);
});

it('refuses an audience over 500 now, or archived', function () {
    expect(fn () => ($this->offerFor)(501))->toThrow(ScheduledOfferRefused::class, 'This audience holds 501 members now');

    $this->audience->delete();
    expect(fn () => ($this->offerFor)())->toThrow(ScheduledOfferRefused::class, 'This audience is archived. Choose another.');
});

it('isn\'t given when the audience has grown past 500, and tells whoever scheduled it', function () {
    $scheduled = ($this->offerFor)();
    $many = array_map(fn (int $id): Member => (new Member)->forceFill(['id' => $id]), range(1, 501));
    $this->travelTo($this->saturday->addMinute());

    expect($scheduled->give($many))->toBeFalse()
        ->and($scheduled->status())->toBe(ScheduledOfferStatus::NotGiven)
        ->and($scheduled->not_given_count)->toBe(501)
        ->and(PromoCode::query()->count())->toBe(0)
        ->and($scheduled->give([]))->toBeFalse('not due any more');

    Notification::assertSentTo($this->owner, OfferNotGiven::class, fn (OfferNotGiven $message): bool => MessageText::forStaff('staff_offer_not_given', 'body', $message->toArray($this->owner)['details'], 'en')
        === 'Win back wasn\'t given: To win back holds 501 members now, and an offer goes to at most 500. Narrow the audience and schedule it again.');
});

it('needs the audience\'s members to give an offer for an audience', function () {
    $scheduled = ($this->offerFor)();
    $this->travelTo($this->saturday->addMinute());

    $scheduled->give();
})->throws(LogicException::class);

it('schedules an offer for an audience in the panel', function () {
    ($this->lapse)('2026-10-31');
    actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(ListScheduledOffers::class)
        ->mountAction(TestAction::make(ScheduleForAudienceAction::class))
        ->fillForm(['audience_id' => $this->audience->id, 'offer' => 'Win back', 'discount' => '20%', 'send_at' => '2026-12-19 09:00:00'])
        ->callMountedAction()
        ->assertHasNoFormErrors()
        ->assertNotified('Scheduled for To win back at 19 Dec 2026, 09:00.');

    expect(ScheduledOffer::query()->sole()->audience_id)->toBe($this->audience->id);
});

it('schedules for an audience through the API, with member_ids or audience_id, not both', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $url = route('api.v1.organizations.scheduled-offers.store', ['organization' => 'demo-gym']);
    $body = ['offer' => 'Win back', 'discount' => '20%', 'send_at' => '2026-12-19T09:00:00+03:00'];

    $this->postJson($url, $body)->assertUnprocessable()->assertJsonValidationErrors(['member_ids', 'audience_id']);
    $this->postJson($url, [...$body, 'audience_id' => $this->audience->id, 'member_ids' => [1]])->assertUnprocessable()->assertJsonValidationErrors(['member_ids']);

    $this->postJson($url, [...$body, 'audience_id' => $this->audience->id])
        ->assertCreated()
        ->assertJsonPath('data.audience.name', 'To win back')
        ->assertJsonPath('data.members_count', 0);
});

<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->members = Member::factory()->count(2)->for($this->main, 'homeBranch')->create();
    $this->elsewhere = Member::factory()->create();
    $this->url = fn (string $name = 'index', array $parameters = []) => route("api.v1.organizations.scheduled-offers.{$name}", ['organization' => 'demo-gym', ...$parameters]);
});

it('schedules an offer for the members sent, leaving out those of another gym, with codes lasting 30 days from the day it goes', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $this->postJson(($this->url)('store'), [
        'offer' => 'Win back December',
        'discount' => '20%',
        'member_ids' => [...$this->members->pluck('id')->all(), $this->elsewhere->id],
        'send_at' => '2026-12-19T09:00:00+03:00',
    ])
        ->assertCreated()
        ->assertJsonPath('data.status', 'scheduled')
        ->assertJsonPath('data.send_at', '2026-12-19T06:00:00+00:00')
        ->assertJsonPath('data.ends_on', '2027-01-18')
        ->assertJsonPath('data.members_count', 2)
        ->assertJsonCount(2, 'data.members');

    expect(PromoCode::query()->count())->toBe(0);
});

it('refuses a time gone and a last day before the day it goes', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $body = ['offer' => 'X', 'discount' => '20%', 'member_ids' => $this->members->pluck('id')->all()];

    $this->postJson(($this->url)('store'), [...$body, 'send_at' => '2026-12-12T09:00:00+03:00'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['send_at' => 'Choose a time in the future, or give the offer now.']);

    $this->postJson(($this->url)('store'), [...$body, 'send_at' => '2026-12-19T09:00:00+03:00', 'ends_on' => '2026-12-18'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['ends_on']);
});

it('lists, filters, shows, changes and cancels, and changes nothing once given', function () {
    $owner = actingAsStaff($this->gym, StaffRole::Owner);
    $scheduled = ScheduledOffer::schedule($owner, $this->members, CarbonImmutable::parse('2026-12-19 09:00', 'Africa/Addis_Ababa'), 'Win back December', '20%', CarbonImmutable::parse('2027-01-18'));
    $given = ScheduledOffer::factory()->for($this->gym)->given(5)->create(['scheduled_by_staff_id' => $owner->id, 'offer' => 'November']);

    $this->getJson(($this->url)('index', ['status' => 'scheduled']))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.offer', 'Win back December');

    $this->getJson(($this->url)('show', ['scheduled_offer' => $scheduled->id]))
        ->assertOk()
        ->assertJsonCount(2, 'data.members');

    $this->patchJson(($this->url)('update', ['scheduled_offer' => $scheduled->id]), ['discount' => '500', 'send_at' => '2026-12-20T09:00:00+03:00'])
        ->assertOk()
        ->assertJsonPath('data.discount', '500')
        ->assertJsonPath('data.send_at', '2026-12-20T06:00:00+00:00');

    $this->postJson(($this->url)('cancel', ['scheduled_offer' => $scheduled->id]))
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $this->patchJson(($this->url)('update', ['scheduled_offer' => $given->id]), ['discount' => '10%'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['scheduled_offer']);
    $this->postJson(($this->url)('cancel', ['scheduled_offer' => $given->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['scheduled_offer']);
});

it('shows a manager only their own offers, and keeps scheduling from receptionists', function () {
    $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $ownersOffer = ScheduledOffer::factory()->for($this->gym)->create(['scheduled_by_staff_id' => $owner->id]);
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson(($this->url)())->assertOk()->assertJsonCount(0, 'data');
    $this->getJson(($this->url)('show', ['scheduled_offer' => $ownersOffer->id]))->assertForbidden();
    $this->postJson(($this->url)('cancel', ['scheduled_offer' => $ownersOffer->id]))->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->getJson(($this->url)())->assertForbidden();
    $this->postJson(($this->url)('store'), ['offer' => 'X', 'discount' => '20%', 'member_ids' => [$this->members->first()->id], 'send_at' => '2026-12-19T09:00:00+03:00'])
        ->assertForbidden();
});

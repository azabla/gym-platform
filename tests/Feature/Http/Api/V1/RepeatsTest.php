<?php

declare(strict_types=1);

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->audience = Audience::factory()->for($this->gym)->create(['name' => 'To win back']);
    $this->url = fn (string $resource, string $name = 'index', array $parameters = []) => route("api.v1.organizations.{$resource}.{$name}", ['organization' => 'demo-gym', ...$parameters]);
    $this->pattern = ['frequency' => 'monthly', 'day' => 1, 'time' => '09:00', 'starts_on' => '2026-12-15'];
});

it('starts, shows, changes and stops a repeating offer', function () {
    actingAsStaff($this->gym, StaffRole::Owner);

    $id = $this->postJson(($this->url)('repeating-offers', 'store'), ['audience_id' => $this->audience->id, 'offer' => 'Come back', 'discount' => '25%', ...$this->pattern])
        ->assertCreated()
        ->assertJsonPath('data.audience.name', 'To win back')
        ->assertJsonPath('data.valid_days', 14)
        ->assertJsonPath('data.next_run_at', '2027-01-01T06:00:00+00:00')
        ->json('data.id');

    $this->patchJson(($this->url)('repeating-offers', 'update', ['repeating_offer' => $id]), ['frequency' => 'weekly', 'day' => 3, 'time' => '18:30', 'starts_on' => '2026-12-15', 'discount' => '30%'])
        ->assertOk()
        ->assertJsonPath('data.discount', '30%')
        ->assertJsonPath('data.next_run_at', '2026-12-16T15:30:00+00:00');

    $this->postJson(($this->url)('repeating-offers', 'stop', ['repeating_offer' => $id]))->assertOk()->assertJsonPath('data.stopped', true);
    $this->getJson(($this->url)('repeating-offers', 'index', ['stopped' => 1]))->assertOk()->assertJsonCount(1, 'data');
});

it('refuses a day it wouldn\'t come every month, a weekday past 7, and an archived audience', function () {
    actingAsStaff($this->gym, StaffRole::Owner);
    $body = ['audience_id' => $this->audience->id, 'offer' => 'X', 'discount' => '25%'];

    $this->postJson(($this->url)('repeating-offers', 'store'), [...$body, ...$this->pattern, 'day' => 31])
        ->assertUnprocessable()->assertJsonValidationErrors(['day' => 'Choose a day from 1 to 28, so it comes every month.']);
    $this->postJson(($this->url)('repeating-offers', 'store'), [...$body, ...$this->pattern, 'frequency' => 'weekly', 'day' => 8])
        ->assertUnprocessable()->assertJsonValidationErrors(['day' => 'Choose a weekday from 1 (Monday) to 7 (Sunday).']);

    $this->audience->delete();
    $this->postJson(($this->url)('repeating-offers', 'store'), [...$body, ...$this->pattern])
        ->assertUnprocessable()->assertJsonValidationErrors(['audience_id']);
});

it('starts and stops a repeating announcement', function () {
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $id = $this->postJson(($this->url)('repeating-announcements', 'store'), ['audience_id' => $this->audience->id, 'title' => 'We miss you', 'body' => 'Come back.', ...$this->pattern, 'frequency' => 'weekly', 'day' => 1])
        ->assertCreated()
        ->assertJsonPath('data.next_run_at', '2026-12-21T06:00:00+00:00')
        ->json('data.id');

    $this->postJson(($this->url)('repeating-announcements', 'stop', ['repeating_announcement' => $id]))->assertOk()->assertJsonPath('data.stopped', true);
});

it('shows a manager only their own, and keeps repeats from receptionists', function () {
    $owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $ownersRepeat = RepeatingOffer::factory()->for($this->gym)->create(['created_by_staff_id' => $owner->id, 'audience_id' => $this->audience->id]);
    actingAsStaff($this->gym, StaffRole::Manager, $this->main);

    $this->getJson(($this->url)('repeating-offers'))->assertOk()->assertJsonCount(0, 'data');
    $this->postJson(($this->url)('repeating-offers', 'stop', ['repeating_offer' => $ownersRepeat->id]))->assertForbidden();

    actingAsStaff($this->gym, StaffRole::Receptionist, $this->main);
    $this->getJson(($this->url)('repeating-offers'))->assertForbidden();
    $this->getJson(($this->url)('repeating-announcements'))->assertForbidden();
});

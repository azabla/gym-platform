<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Notifications\MembershipExtendedForPause;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->admin = User::factory()->create();
    $this->branch = Branch::factory()->for($this->gym)->create();

    $this->membership = fn (string $startsOn, string $endsOn, ?Member $member = null): Membership => Membership::factory()
        ->for($member ?? Member::factory()->for($this->branch, 'homeBranch')->create())
        ->create(['starts_on' => $startsOn, 'ends_on' => $endsOn]);

    // Paused on 10 November, resumed on 20 November: shut 10 days, the 10th to the 19th.
    $this->pauseFromTheTenthToTheTwentieth = function (): void {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Africa/Addis_Ababa'));
        $this->gym->suspend($this->admin, 'Renovation.');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Africa/Addis_Ababa'));
        $this->gym->resume($this->admin, 'Done.');
    };
});

it('gives each membership back the paused days it had, logs it and tells the member', function () {
    $running = ($this->membership)('2026-11-01', '2026-11-30');
    $startedDuring = ($this->membership)('2026-11-15', '2026-12-14');
    $endedDuring = ($this->membership)('2026-10-13', '2026-11-12');
    $endedBefore = ($this->membership)('2026-10-01', '2026-10-31');
    $cancelled = Membership::factory()->cancelled()->for(Member::factory()->for($this->branch, 'homeBranch'))->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-11-30']);

    ($this->pauseFromTheTenthToTheTwentieth)();

    expect($running->refresh()->ends_on->toDateString())->toBe('2026-12-10')
        ->and($startedDuring->refresh()->ends_on->toDateString())->toBe('2026-12-19')
        ->and($endedDuring->refresh()->ends_on->toDateString())->toBe('2026-11-15')
        ->and($endedBefore->refresh()->ends_on->toDateString())->toBe('2026-10-31')
        ->and($cancelled->refresh()->ends_on->toDateString())->toBe('2026-11-30');

    $entry = ActivityRecord::query()->where('action', ActivityAction::MembershipExtendedForPause)->where('subject_id', $running->id)->sole();
    expect($entry->details['days'])->toBe(10)
        ->and($entry->staff_id)->toBeNull()
        ->and(ActivityRecord::query()->where('action', ActivityAction::MembershipExtendedForPause)->count())->toBe(3);

    Notification::assertSentTo($running->member, MembershipExtendedForPause::class, fn (MembershipExtendedForPause $message): bool => $message->toArray($running->member)['details']['membership_ends_on'] === '2026-12-10');
    Notification::assertNotSentTo($endedBefore->member, MembershipExtendedForPause::class);
});

it('moves a membership queued after another once, not twice', function () {
    $member = Member::factory()->for($this->branch, 'homeBranch')->create();
    $current = ($this->membership)('2026-10-20', '2026-11-14', $member);
    $queued = ($this->membership)('2026-11-15', '2026-12-14', $member);

    ($this->pauseFromTheTenthToTheTwentieth)();

    // The current one had 5 paused days (10th to 14th); the queued one moves by those and is then out of the pause.
    expect($current->refresh()->ends_on->toDateString())->toBe('2026-11-19')
        ->and($queued->refresh()->starts_on->toDateString())->toBe('2026-11-20')
        ->and($queued->ends_on->toDateString())->toBe('2026-12-19');
});

it('extends nothing when the gym is resumed the day it was paused', function () {
    $running = ($this->membership)('2026-11-01', '2026-11-30');

    $this->travelTo(CarbonImmutable::parse('2026-11-10 08:00', 'Africa/Addis_Ababa'));
    $this->gym->suspend($this->admin, 'By mistake.');
    $this->travelTo(CarbonImmutable::parse('2026-11-10 09:00', 'Africa/Addis_Ababa'));
    $this->gym->resume($this->admin);

    expect($running->refresh()->ends_on->toDateString())->toBe('2026-11-30');
    Notification::assertNothingSent();
});

it('extends memberships when a pause for an unpaid bill ends on payment', function () {
    $running = ($this->membership)('2026-11-01', '2026-11-30');

    $this->travelTo(CarbonImmutable::parse('2026-11-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym->suspendForUnpaidBill('INV-000001 unpaid.');
    $this->travelTo(CarbonImmutable::parse('2026-11-13 10:00', 'Africa/Addis_Ababa'));
    $this->gym->resumeFromUnpaidBill('Paid.');

    expect($running->refresh()->ends_on->toDateString())->toBe('2026-12-03');
});

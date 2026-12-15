<?php

declare(strict_types=1);

use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Shared\Repeats\Repetition;
use App\Notifications\RepeatStopped;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->owner = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Owner]);
    $this->plan = Plan::factory()->for($this->gym)->create(['price' => Money::of('1,500')]);
    $this->lapse = function (string $endsOn): Member {
        $member = Member::factory()->for($this->main, 'homeBranch')->create();
        Membership::factory()->for($member)->for($this->plan)->create(['starts_on' => CarbonImmutable::parse($endsOn)->subMonth()->toDateString(), 'ends_on' => $endsOn]);

        return $member;
    };
    $this->audience = Audience::named($this->owner, 'To win back', new AudienceRules(toWinBack: true));
    $this->weekly = fn (int $weekday = 3): Repetition => new Repetition('weekly', $weekday, '09:00', 'Africa/Addis_Ababa', '2026-12-15');
    $this->repeat = fn (): RepeatingOffer => RepeatingOffer::start($this->owner, $this->audience, ($this->weekly)(), 'Come back', '25%', validDays: 10);
    $this->makeAndGive = function (string $at): void {
        $this->travelTo(CarbonImmutable::parse($at, 'Africa/Addis_Ababa'));
        app(CurrentOrganization::class)->clear();
        $this->artisan('repeats:make-due');
        $this->travelTo(CarbonImmutable::parse($at, 'Africa/Addis_Ababa')->addDay());
        $this->artisan('offers:give-due');
        actingAsOrganization($this->gym);
    };
});

it('makes each run a day ahead, once, as a scheduled offer for the audience', function () {
    $repeating = ($this->repeat)();
    expect($repeating->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-16 09:00');

    app(CurrentOrganization::class)->clear();
    $this->artisan('repeats:make-due')->expectsOutput('Made 1 run.');
    $this->artisan('repeats:make-due')->expectsOutput('Made 0 runs.');
    actingAsOrganization($this->gym);

    $run = ScheduledOffer::query()->sole();
    expect($run->repeating_offer_id)->toBe($repeating->id)
        ->and($run->audience_id)->toBe($this->audience->id)
        ->and($run->send_at->setTimezone('Africa/Addis_Ababa')->format('Y-m-d H:i'))->toBe('2026-12-16 09:00')
        ->and($run->ends_on->toDateString())->toBe('2026-12-25', '10 days from the day it goes')
        ->and($repeating->fresh()->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d'))->toBe('2026-12-23');
});

it('skips members holding a live code from an earlier run, but not one whose code ended or was used', function () {
    $holder = ($this->lapse)('2026-11-01');
    $repeating = ($this->repeat)();

    ($this->makeAndGive)('2026-12-15 10:00');
    expect(PromoCode::query()->where('member_id', $holder->id)->count())->toBe(1);

    $newlyLapsed = ($this->lapse)('2026-11-10');
    ($this->makeAndGive)('2026-12-22 10:00');
    $secondRun = ScheduledOffer::query()->where('repeating_offer_id', $repeating->id)->latest('id')->firstOrFail();
    expect(PromoCode::query()->where('member_id', $holder->id)->count())->toBe(1, 'still holds the first, until the 25th')
        ->and(PromoCode::query()->where('member_id', $newlyLapsed->id)->count())->toBe(1)
        ->and([$secondRun->given_count, $secondRun->skipped_count])->toBe([1, 1]);

    ($this->makeAndGive)('2026-12-29 10:00');
    expect(PromoCode::query()->where('member_id', $holder->id)->count())->toBe(2, 'the first ended on the 25th');
});

it('doesn\'t make up runs missed while the gym was paused', function () {
    $repeating = ($this->repeat)();
    $this->gym->forceFill(['suspended_at' => CarbonImmutable::now()])->save();
    $this->travelTo(CarbonImmutable::parse('2026-12-20 10:00', 'Africa/Addis_Ababa'));
    app(CurrentOrganization::class)->clear();
    $this->artisan('repeats:make-due')->expectsOutput('Made 0 runs.');

    $this->gym->forceFill(['suspended_at' => null])->save();
    $this->artisan('repeats:make-due')->expectsOutput('Made 0 runs.');
    actingAsOrganization($this->gym);

    expect($repeating->fresh()->next_run_at?->setTimezone('Africa/Addis_Ababa')->format('Y-m-d'))->toBe('2026-12-23')
        ->and(ScheduledOffer::query()->count())->toBe(0);
});

it('cancels the run made when stopped, and stops by itself when its audience is archived', function () {
    $repeating = ($this->repeat)();
    $repeating->makeNextRun();
    $repeating->stop();

    expect(ScheduledOffer::query()->sole()->status())->toBe(ScheduledOfferStatus::Cancelled)
        ->and($repeating->fresh()->next_run_at)->toBeNull();

    $other = ($this->repeat)();
    $this->audience->delete();
    expect($other->makeNextRun())->toBeNull()
        ->and($other->fresh()->stopped_at)->not->toBeNull();
    Notification::assertSentTo($this->owner, RepeatStopped::class);
});

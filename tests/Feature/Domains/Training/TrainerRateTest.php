<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainerRateKind;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->branch = Branch::factory()->for($this->gym)->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->pack = TrainingPack::factory()->for(Member::factory()->for($this->branch, 'homeBranch'))->trainedBy($this->trainer)->create([
        'price' => Money::of('6,000'), 'sessions_count' => 10,
    ]);
    $this->session = fn (string $local): TrainingSession => TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc()]);
});

it('earns a share of the session\'s price or a fixed amount, logging each change', function () {
    TrainerRate::setFor($this->trainer, TrainerRateKind::Percent, 40, $this->owner);

    expect(TrainerRate::earnedFor($this->pack))->toEqual(Money::of('240'));

    TrainerRate::setFor($this->trainer, TrainerRateKind::PerSession, Money::of('300'), $this->owner);

    expect(TrainerRate::earnedFor($this->pack))->toEqual(Money::of('300'))
        ->and(TrainerRate::query()->count())->toBe(1)
        ->and(ActivityRecord::query()->where('action', ActivityAction::TrainerRateSet)->latest('id')->first()->details)
        ->toMatchArray(['rate' => '300.00 ETB', 'was' => '40%']);

    expect(fn () => TrainerRate::setFor($this->trainer, TrainerRateKind::Percent, 101, $this->owner))->toThrow(InvalidArgumentException::class)
        ->and(fn () => TrainerRate::setFor($this->trainer, TrainerRateKind::PerSession, 20, $this->owner))->toThrow(InvalidArgumentException::class);
});

it('fixes what a session earned when it is marked, so a new rate changes only later sessions', function () {
    $first = ($this->session)('2026-11-28 07:00');
    $second = ($this->session)('2026-11-29 07:00');
    $unpaid = ($this->session)('2026-11-27 07:00');
    $unpaid->markDone($this->trainer, CarbonImmutable::now());

    TrainerRate::setFor($this->trainer, TrainerRateKind::Percent, 40, $this->owner);
    $first->markDone($this->trainer, CarbonImmutable::now());
    TrainerRate::setFor($this->trainer, TrainerRateKind::Percent, 50, $this->owner);
    $second->markNoShow($this->trainer, CarbonImmutable::now());

    expect($unpaid->refresh()->earned())->toBeNull()
        ->and($first->refresh()->earned())->toEqual(Money::of('240'))
        ->and($second->refresh()->earned())->toEqual(Money::of('300'));
});

it('adds up each trainer\'s sessions and earnings in a period, leaving out sessions not used', function () {
    TrainerRate::setFor($this->trainer, TrainerRateKind::PerSession, Money::of('250'), $this->owner);
    ($this->session)('2026-11-01 07:00')->markDone($this->trainer, CarbonImmutable::now());
    ($this->session)('2026-11-30 20:00')->markNoShow($this->trainer, CarbonImmutable::now());
    ($this->session)('2026-12-01 06:00')->markDone($this->trainer, CarbonImmutable::now());
    TrainingSession::factory()->for($this->pack, 'pack')->status(TrainingSessionStatus::Cancelled)->create(['starts_at' => CarbonImmutable::parse('2026-11-15 07:00', 'Africa/Addis_Ababa')]);

    $november = TrainingSession::earningsBetween(CarbonImmutable::parse('2026-11-01', 'Africa/Addis_Ababa'), CarbonImmutable::parse('2026-12-01', 'Africa/Addis_Ababa'));

    expect($november[$this->trainer->id])->toEqual(['completed' => 1, 'no_shows' => 1, 'earned' => Money::of('500')]);
});

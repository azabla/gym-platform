<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use App\Notifications\TrainingSessionCancelledByTheGym;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    // Tuesday 1 December 2026, 06:00 where the gym is.
    $this->travelTo(CarbonImmutable::parse('2026-12-01 06:00', 'Africa/Addis_Ababa'));
    $this->now = CarbonImmutable::now();
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->pack = TrainingPack::factory()->for($this->member)->trainedBy($this->trainer)->create([
        'branch_id' => $this->main->id, 'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31',
    ]);
    $this->at = fn (string $local): CarbonImmutable => CarbonImmutable::parse($local, 'Africa/Addis_Ababa')->utc();
    $this->local = fn (array $moments): array => array_map(fn (CarbonImmutable $moment): string => $moment->setTimezone('Africa/Addis_Ababa')->format('H:i'), $moments);
});

it('sets a trainer\'s week, refusing windows out of order, at another gym\'s or a branch they don\'t work at, or overlapping', function () {
    $week = [
        ['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '10:00'],
        ['weekday' => 2, 'branch_id' => $this->bole->id, 'starts_at' => '15:00', 'ends_at' => '18:00'],
    ];

    TrainerHour::setFor($this->trainer, $week);

    expect(TrainerHour::query()->count())->toBe(2);

    $this->trainer->assignToBranches($this->main);

    expect(TrainerHour::refusalToSet($this->trainer, $week)?->getMessage())->toBe('Choose branches the trainer works at.')
        ->and(TrainerHour::refusalToSet($this->trainer, [['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '10:00', 'ends_at' => '09:00']])?->getMessage())->toBe('Each window must end after it starts, on a weekday.')
        ->and(TrainerHour::refusalToSet($this->trainer, [
            ['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '10:00'],
            ['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '09:30', 'ends_at' => '11:00'],
        ])?->getMessage())->toBe('Two windows on the same day overlap.');

    TrainerHour::setFor($this->trainer, []);

    expect(TrainerHour::query()->count())->toBe(0);
});

it('books only inside the trainer\'s windows at the training\'s branch, never on their time off', function () {
    TrainerHour::setFor($this->trainer, [
        ['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '07:00', 'ends_at' => '10:00'],
        ['weekday' => 3, 'branch_id' => $this->bole->id, 'starts_at' => '07:00', 'ends_at' => '10:00'],
    ]);
    $refusal = fn (string $local, int $minutes = 60): ?string => $this->pack->refusalToBook(($this->at)($local), $minutes, false, $this->now)?->getMessage();

    expect($refusal('2026-12-01 07:00'))->toBeNull()
        ->and($refusal('2026-12-01 09:00'))->toBeNull()
        ->and($refusal('2026-12-01 09:30'))->toBe('The trainer doesn\'t work at this branch then. Choose one of the free times.')
        ->and($refusal('2026-12-02 07:00'))->toBe('The trainer doesn\'t work at this branch then. Choose one of the free times.');

    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-08'), CarbonImmutable::parse('2026-12-08'), 'Sick', $this->trainer, $this->now);

    expect($refusal('2026-12-08 07:00'))->toBe('The trainer is off that day.');
});

it('keeps sessions within the branch\'s hours and off its closures, for a trainer without set hours too', function () {
    $this->main->replaceOpeningHours(array_map(fn (int $weekday): array => ['weekday' => $weekday, 'opens_at' => '06:00:00', 'closes_at' => '21:00:00'], range(1, 6)));
    BranchClosure::schedule($this->owner, [$this->main], CarbonImmutable::parse('2026-12-10'), CarbonImmutable::parse('2026-12-10'), 'Repairs');
    $refusal = fn (string $local): ?string => $this->pack->refusalToBook(($this->at)($local), 60, false, $this->now)?->getMessage();

    expect($refusal('2026-12-01 20:00'))->toBeNull()
        ->and($refusal('2026-12-01 20:30'))->toBe('The branch is closed then.')
        ->and($refusal('2026-12-06 08:00'))->toBe('The branch is closed then.')
        ->and($refusal('2026-12-10 08:00'))->toBe('The branch is closed then.');
});

it('offers the free start times every 30 minutes, leaving out sessions booked and times past', function () {
    TrainerHour::setFor($this->trainer, [['weekday' => 2, 'branch_id' => $this->main->id, 'starts_at' => '05:00', 'ends_at' => '09:00']]);
    TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => ($this->at)('2026-12-01 07:00')]);

    expect(($this->local)($this->pack->freeTimes(CarbonImmutable::parse('2026-12-01'), 30, $this->now)))->toBe(['06:30', '08:00', '08:30'])
        ->and(($this->local)($this->pack->freeTimes(CarbonImmutable::parse('2026-12-08'), 30, $this->now)))->toBe(['05:00', '05:30', '06:00', '06:30', '07:00', '07:30', '08:00', '08:30'])
        ->and($this->pack->freeTimes(CarbonImmutable::parse('2026-12-09'), 60, $this->now))->toBe([])
        ->and($this->pack->freeTimes(CarbonImmutable::parse('2027-01-05'), 60, $this->now))->toBe([]);
});

it('cancels the sessions on new time off, telling the members, and refuses days past or out of order', function () {
    $onTheDay = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => ($this->at)('2026-12-03 07:00')]);
    $asked = TrainingSession::factory()->for($this->pack, 'pack')->status(TrainingSessionStatus::Requested)->create(['starts_at' => ($this->at)('2026-12-04 07:00')]);
    $after = TrainingSession::factory()->for($this->pack, 'pack')->create(['starts_at' => ($this->at)('2026-12-05 07:00')]);

    expect(TrainerTimeOff::sessionsDuring($this->trainer, CarbonImmutable::parse('2026-12-03'), CarbonImmutable::parse('2026-12-04')))->toHaveCount(2);

    TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-03'), CarbonImmutable::parse('2026-12-04'), 'Holiday', $this->owner, $this->now);

    expect($onTheDay->refresh()->status)->toBe(TrainingSessionStatus::Cancelled)
        ->and($asked->refresh()->status)->toBe(TrainingSessionStatus::Cancelled)
        ->and($after->refresh()->status)->toBe(TrainingSessionStatus::Booked);

    Notification::assertSentToTimes($this->member, TrainingSessionCancelledByTheGym::class, 2);

    expect(fn () => TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-11-30'), CarbonImmutable::parse('2026-11-30'), null, $this->owner, $this->now))->toThrow(TrainingRefused::class, 'Time off can start today at the earliest.')
        ->and(fn () => TrainerTimeOff::add($this->trainer, CarbonImmutable::parse('2026-12-05'), CarbonImmutable::parse('2026-12-04'), null, $this->owner, $this->now))->toThrow(TrainingRefused::class, 'Time off can\'t end before it starts.');
});

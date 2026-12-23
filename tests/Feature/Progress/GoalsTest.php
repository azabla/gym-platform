<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Enums\ProgressGoalStatus;
use App\Domains\Training\Exceptions\ProgressRefused;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Notifications\ProgressGoalReachedForYou;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']));
    $this->member = Member::factory()->for(Branch::factory()->for($this->gym)->create(), 'homeBranch')->create();
    $this->trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);
    Measurement::record($this->member, CarbonImmutable::parse('2026-12-01'), ['weight' => 82, 'muscle_mass' => 30], $this->trainer);
    $this->today = CarbonImmutable::parse('2026-12-17');
});

it('sets a goal from the latest value, reaches it with a later measurement and tells the member', function () {
    $goal = ProgressGoal::set($this->member, Measure::Weight, 75.04, CarbonImmutable::parse('2027-03-01'), $this->trainer);

    expect($goal->start_value)->toBe(82.0)
        ->and($goal->target)->toBe(75.0)
        ->and($goal->statusOn($this->today))->toBe(ProgressGoalStatus::Active)
        ->and($goal->progressAt(78.5))->toBe(0.5)
        ->and($goal->progressAt(90))->toBe(0.0);

    Measurement::record($this->member, $this->today, ['weight' => 75.5], null);
    expect($goal->refresh()->reached_at)->toBeNull();

    $reaching = Measurement::record($this->member, $this->today, ['weight' => 74.8], null);
    expect($goal->refresh()->statusOn($this->today))->toBe(ProgressGoalStatus::Reached)
        ->and($goal->reached_by_measurement_id)->toBe($reaching->id)
        ->and($goal->progressAt(74.8))->toBe(1.0);

    Notification::assertSentToTimes($this->member, ProgressGoalReachedForYou::class, 1);
    Notification::assertSentTo($this->member, ProgressGoalReachedForYou::class, fn (ProgressGoalReachedForYou $message): bool => $message->toArray($this->member) === [
        'details' => ['target' => '75.0 kg', 'gym' => 'Demo Gym'],
        'data' => ['goal_id' => (string) $goal->id, 'measure' => 'weight'],
    ]);
});

it('reaches a goal upwards, misses one whose day passed, and stops one while open', function () {
    $muscle = ProgressGoal::set($this->member, Measure::MuscleMass, 32, null, null);
    $weight = ProgressGoal::set($this->member, Measure::Weight, 78, CarbonImmutable::parse('2026-12-20'), null);

    Measurement::record($this->member, $this->today, ['muscle_mass' => 32], null);
    expect($muscle->refresh()->statusOn($this->today))->toBe(ProgressGoalStatus::Reached)
        ->and($weight->statusOn(CarbonImmutable::parse('2026-12-21')))->toBe(ProgressGoalStatus::Missed);

    $weight->stop();
    expect($weight->refresh()->statusOn($this->today))->toBe(ProgressGoalStatus::Stopped)
        ->and(fn () => $weight->stop())->toThrow(ProgressRefused::class, 'This goal is already reached or stopped.')
        ->and(fn () => $muscle->stop())->toThrow(ProgressRefused::class);

    expect(ProgressGoal::set($this->member, Measure::Weight, 76, null, null)->start_value)->toBe(82.0);
});

it('refuses a goal with nothing to start from, out of range, already there, a day passed or a second open one', function (Closure $set, string $message, string $field) {
    try {
        $set($this);
        $this->fail('Not refused');
    } catch (ProgressRefused $refusal) {
        expect($refusal->getMessage())->toBe($message)
            ->and($refusal->field)->toBe($field);
    }
})->with([
    'never measured' => [fn ($test) => ProgressGoal::set($test->member, Measure::Waist, 80, null, null), 'Record the member\'s waist first, to set a goal from it.', 'measure'],
    'out of range' => [fn ($test) => ProgressGoal::set($test->member, Measure::Weight, 10, null, null), 'Weight must be from 20.0 kg to 400.0 kg.', 'target'],
    'already there' => [fn ($test) => ProgressGoal::set($test->member, Measure::Weight, 82, null, null), 'The target is where the member is now. Choose another.', 'target'],
    'day passed' => [fn ($test) => ProgressGoal::set($test->member, Measure::Weight, 75, CarbonImmutable::parse('2026-12-16'), null), 'The goal\'s day can\'t be before today.', 'by_on'],
    'second open' => [function ($test) {
        ProgressGoal::set($test->member, Measure::Weight, 75, null, null);

        return ProgressGoal::set($test->member, Measure::Weight, 70, null, null);
    }, 'There is already a goal for weight. Stop it first.', 'measure'],
]);

it('keeps a goal reached when the measurement that reached it is deleted', function () {
    $goal = ProgressGoal::set($this->member, Measure::Weight, 80, null, $this->trainer);
    $reaching = Measurement::record($this->member, $this->today, ['weight' => 79.5], $this->trainer);

    $reaching->delete();

    expect($goal->refresh()->reached_at)->not->toBeNull()
        ->and($goal->reached_by_measurement_id)->toBeNull()
        ->and($goal->organization_id)->toBe($this->gym->id);
});

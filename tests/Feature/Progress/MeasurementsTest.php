<?php

declare(strict_types=1);

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Exceptions\ProgressRefused;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Gate;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 10:00', 'Africa/Addis_Ababa'));
    $this->gym = actingAsOrganization(Organization::factory()->create(['timezone' => 'Africa/Addis_Ababa']));
    $this->main = Branch::factory()->for($this->gym)->create();
    $this->bole = Branch::factory()->for($this->gym)->create();
    $this->member = Member::factory()->for($this->main, 'homeBranch')->create();
});

it('records any of the measures, rounded, by the member or a staff member, and works out BMI from the latest height', function () {
    $trainer = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Trainer]);

    Measurement::record($this->member, CarbonImmutable::parse('2026-10-01'), ['weight' => 84, 'height' => 175.04], $trainer);
    $november = Measurement::record($this->member, CarbonImmutable::parse('2026-11-01'), ['weight' => '81.96', 'waist' => 90, 'resting_heart_rate' => 61.6, 'body_fat' => ''], null, '  After a holiday ');
    Measurement::record($this->member, CarbonImmutable::parse('2026-12-17'), ['waist' => 88.5], null);

    expect($november->values())->toBe(['weight' => 82.0, 'waist' => 90.0, 'resting_heart_rate' => 62.0])
        ->and($november->recorded_by_staff_id)->toBeNull()
        ->and($november->note)->toBe('After a holiday')
        ->and($november->refresh()->bmi())->toBe(26.8)
        ->and(Measurement::bmiFrom(84, 175))->toBe(27.4)
        ->and(Measurement::latestOf($this->member)['waist']['value'])->toBe(88.5)
        ->and(Measurement::latestOf($this->member)['weight']['taken_on']->toDateString())->toBe('2026-11-01')
        ->and(Measurement::firstOf($this->member)['weight']['value'])->toBe(84.0)
        ->and(array_keys(Measurement::latestOf($this->member)))->toBe(['weight', 'height', 'waist', 'resting_heart_rate'])
        ->and(Measure::Weight->format(82))->toBe('82.0 kg')
        ->and(Measure::RestingHeartRate->format(62))->toBe('62 bpm');
});

it('refuses nothing measured, a value out of range, a day ahead and an archived member', function (Closure $record, string $message, string $field) {
    try {
        $record($this);
        $this->fail('Not refused');
    } catch (ProgressRefused $refusal) {
        expect($refusal->getMessage())->toBe($message)
            ->and($refusal->field)->toBe($field);
    }

    expect(Measurement::query()->count())->toBe(0);
})->with([
    'nothing' => [fn ($test) => Measurement::record($test->member, CarbonImmutable::parse('2026-12-17'), ['weight' => null, 'waist' => ''], null), 'Enter at least one measurement.', 'measures'],
    'too light' => [fn ($test) => Measurement::record($test->member, CarbonImmutable::parse('2026-12-17'), ['weight' => 8], null), 'Weight must be from 20.0 kg to 400.0 kg.', 'weight'],
    'heart rate' => [fn ($test) => Measurement::record($test->member, CarbonImmutable::parse('2026-12-17'), ['resting_heart_rate' => 300], null), 'Resting heart rate must be from 25 bpm to 220 bpm.', 'resting_heart_rate'],
    'tomorrow' => [fn ($test) => Measurement::record($test->member, CarbonImmutable::parse('2026-12-18'), ['weight' => 80], null), 'A measurement can\'t be dated in the future.', 'taken_on'],
    'archived' => [function ($test) {
        $test->member->delete();

        return Measurement::record($test->member, CarbonImmutable::parse('2026-12-17'), ['weight' => 80], null);
    }, 'This member is archived.', 'member_id'],
]);

it('lets owners, managers at the member\'s branch and the member\'s trainers track them, not receptionists or accountants', function () {
    $trainer = staffAt($this->gym, StaffRole::Trainer);
    $otherTrainer = staffAt($this->gym, StaffRole::Trainer);
    $formerTrainer = staffAt($this->gym, StaffRole::Trainer);
    TrainingPack::factory()->for($this->member)->create(['trainer_staff_id' => $trainer->id, 'branch_id' => $this->main->id]);
    TrainingPack::factory()->for($this->member)->create(['trainer_staff_id' => $formerTrainer->id, 'branch_id' => $this->main->id, 'cancelled_at' => now(), 'cancelled_by_staff_id' => $formerTrainer->id, 'cancel_reason' => 'Moved away']);

    $mayTrack = fn (Staff $staff): bool => mayAs($staff, 'track', [Measurement::class, $this->member]);

    expect($mayTrack(staffAt($this->gym, StaffRole::Owner)))->toBeTrue()
        ->and($mayTrack(staffAt($this->gym, StaffRole::Manager, $this->main)))->toBeTrue()
        ->and($mayTrack(staffAt($this->gym, StaffRole::Manager, $this->bole)))->toBeFalse()
        ->and($mayTrack(staffAt($this->gym, StaffRole::Receptionist, $this->main)))->toBeFalse()
        ->and($mayTrack(staffAt($this->gym, StaffRole::Accountant, $this->main)))->toBeFalse()
        ->and($mayTrack($trainer))->toBeTrue()
        ->and($mayTrack($otherTrainer))->toBeFalse()
        ->and($mayTrack($formerTrainer))->toBeFalse();
});

it('lets the staff member who recorded an entry delete it, and owners and managers any', function () {
    $trainer = staffAt($this->gym, StaffRole::Trainer);
    TrainingPack::factory()->for($this->member)->create(['trainer_staff_id' => $trainer->id, 'branch_id' => $this->main->id]);
    $theirs = Measurement::record($this->member, CarbonImmutable::parse('2026-12-17'), ['weight' => 80], $trainer);
    $members = Measurement::record($this->member, CarbonImmutable::parse('2026-12-17'), ['weight' => 80.5], null);

    expect(mayAs($trainer, 'delete', $theirs))->toBeTrue()
        ->and(mayAs($trainer, 'delete', $members))->toBeFalse()
        ->and(mayAs(staffAt($this->gym, StaffRole::Manager, $this->main), 'delete', $members))->toBeTrue();
});

function staffAt(Organization $gym, StaffRole $role, Branch ...$branches): Staff
{
    $staff = Staff::factory()->for($gym)->create(['role' => $role]);

    if ($branches !== []) {
        $staff->assignToBranches(...$branches);
    }

    return $staff;
}

/**
 * Whether the staff member, working in their gym, may do it.
 */
function mayAs(Staff $staff, string $ability, mixed $arguments): bool
{
    app(CurrentStaff::class)->set($staff);

    return Gate::forUser($staff->user)->allows($ability, $arguments);
}

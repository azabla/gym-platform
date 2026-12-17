<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Enums\ProgressGoalStatus;
use App\Domains\Training\Events\ProgressGoalReached;
use App\Domains\Training\Exceptions\ProgressRefused;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A member's goal for one measure (ADR 0074), such as weight 75 kg by
 * 1 March: from the latest value when set, towards the target, by an
 * optional day. A later measurement at or past the target reaches it and
 * the member is told. One open goal a measure; the member or a staff member
 * who tracks them sets and stops it.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $member_id
 * @property Measure $measure
 * @property float $start_value
 * @property float $target
 * @property CarbonImmutable|null $by_on
 * @property int|null $set_by_staff_id
 * @property CarbonImmutable|null $reached_at
 * @property int|null $reached_by_measurement_id
 * @property CarbonImmutable|null $stopped_at
 */
class ProgressGoal extends Model
{
    use BelongsToOrganization;

    /**
     * Set the member a goal for the measure, from its latest value, by a
     * staff member or, with none, by the member.
     *
     * @throws ProgressRefused
     */
    public static function set(Member $member, Measure $measure, float $target, ?CarbonImmutable $byOn, ?Staff $by): self
    {
        $target = round($target, $measure->decimals());
        $current = Measurement::latestOf($member)[$measure->value]['value'] ?? null;
        $today = Organization::query()->findOrFail($member->organization_id)->today();

        $refusal = match (true) {
            $member->trashed() => ProgressRefused::memberArchived(),
            $current === null => ProgressRefused::nothingToStartFrom($measure),
            $target < $measure->least() || $target > $measure->most() => ProgressRefused::outOfRange($measure, 'target'),
            $target === $current => ProgressRefused::alreadyThere(),
            $byOn !== null && $byOn->lessThan($today) => ProgressRefused::byDayPassed(),
            self::query()->where('member_id', $member->id)->where('measure', $measure->value)->open()->exists() => ProgressRefused::goalAlreadyOpen($measure),
            default => null,
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        $goal = new self;
        $goal->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->id,
            'measure' => $measure,
            'start_value' => $current,
            'target' => $target,
            'by_on' => $byOn?->toDateString(),
            'set_by_staff_id' => $by?->id,
        ])->save();

        return $goal;
    }

    /**
     * Mark the member's open goals the measurement reaches as reached, and
     * announce each.
     */
    public static function reachedBy(Measurement $measurement): void
    {
        DB::transaction(function () use ($measurement): void {
            $goals = self::query()->where('member_id', $measurement->member_id)->open()->lockForUpdate()->get();

            foreach ($goals as $goal) {
                $value = $measurement->valueOf($goal->measure);

                if ($value !== null && $goal->isReachedAt($value)) {
                    $goal->forceFill(['reached_at' => CarbonImmutable::now(), 'reached_by_measurement_id' => $measurement->id])->save();

                    ProgressGoalReached::dispatch($goal);
                }
            }
        });
    }

    /**
     * Stop the goal while it is open.
     *
     * @throws ProgressRefused
     */
    public function stop(): void
    {
        if ($this->reached_at !== null || $this->stopped_at !== null) {
            throw ProgressRefused::goalOver();
        }

        $this->forceFill(['stopped_at' => CarbonImmutable::now()])->save();
    }

    /**
     * Whether a value is at or past the target, coming from the start.
     */
    public function isReachedAt(float $value): bool
    {
        return $this->target < $this->start_value ? $value <= $this->target : $value >= $this->target;
    }

    public function statusOn(CarbonImmutable $today): ProgressGoalStatus
    {
        return match (true) {
            $this->reached_at !== null => ProgressGoalStatus::Reached,
            $this->stopped_at !== null => ProgressGoalStatus::Stopped,
            $this->by_on !== null && $this->by_on->lessThan($today) => ProgressGoalStatus::Missed,
            default => ProgressGoalStatus::Active,
        };
    }

    /**
     * How far from the start towards the target a value is, from 0 to 1.
     */
    public function progressAt(float $value): float
    {
        $share = ($value - $this->start_value) / ($this->target - $this->start_value);

        return round(max(0, min(1, $share)), 2);
    }

    /**
     * Goals neither reached nor stopped.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('reached_at')->whereNull('stopped_at');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function setBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'set_by_staff_id')->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'measure' => Measure::class,
            'start_value' => 'float',
            'target' => 'float',
            'by_on' => 'immutable_date',
            'reached_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
        ];
    }
}

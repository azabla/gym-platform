<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Events\TrainerTimeOffAdded;
use App\Domains\Training\Events\TrainerTimeOffRemoved;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Policies\TrainerTimeOffPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Days a trainer doesn't work (ADR 0054), such as sick or on holiday: one day
 * or a range, both included, with an optional reason. Nothing is booked on
 * them, and adding them cancels the sessions already booked or asked for on
 * those days, telling the members.
 *
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property LeaveKind|null $kind none when recorded before kinds were kept (ADR 0085)
 */
#[UsePolicy(TrainerTimeOffPolicy::class)]
class TrainerTimeOff extends Model
{
    use BelongsToOrganization;

    /** The most days in one go. */
    public const MOST_DAYS = 366;

    protected $table = 'trainer_time_off';

    /**
     * Give the trainer the days off, from today or later, cancelling their
     * sessions booked or asked for on those days (each one's member is told).
     *
     * @throws TrainingRefused when the days are out of order or already past
     */
    public static function add(Staff $trainer, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?string $reason, Staff $addedBy, CarbonImmutable $now, LeaveKind $kind = LeaveKind::Other): self
    {
        $today = Organization::query()->findOrFail($trainer->organization_id)->today();

        if ($endsOn->lessThan($startsOn)) {
            throw TrainingRefused::timeOffOutOfOrder();
        }

        if ($startsOn->diffInDays($endsOn) >= self::MOST_DAYS) {
            throw TrainingRefused::timeOffTooLong(self::MOST_DAYS);
        }

        if ($startsOn->lessThan($today)) {
            throw TrainingRefused::timeOffInThePast();
        }

        return DB::transaction(function () use ($trainer, $startsOn, $endsOn, $reason, $addedBy, $now, $kind): self {
            $timeOff = new self;
            $timeOff->forceFill([
                'organization_id' => $trainer->organization_id,
                'trainer_staff_id' => $trainer->id,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'reason' => $reason === null || trim($reason) === '' ? null : trim($reason),
                'kind' => $kind,
                'added_by_staff_id' => $addedBy->id,
            ])->save();

            foreach (static::sessionsDuring($trainer, $startsOn, $endsOn) as $session) {
                $session->cancel($addedBy, $now);
            }

            TrainerTimeOffAdded::dispatch($timeOff);

            return $timeOff;
        });
    }

    /**
     * Remove the time off: the trainer works on those days again. Sessions
     * cancelled for it stay cancelled.
     */
    public function remove(): void
    {
        DB::transaction(function (): void {
            $this->delete();

            TrainerTimeOffRemoved::dispatch($this->trainer()->firstOrFail(), $this->starts_on, $this->ends_on);
        });
    }

    /**
     * The trainer's sessions booked or asked for on the days, which time off
     * on them would cancel.
     *
     * @return Collection<int, TrainingSession>
     */
    public static function sessionsDuring(Staff $trainer, CarbonImmutable $startsOn, CarbonImmutable $endsOn): Collection
    {
        $timezone = Organization::query()->findOrFail($trainer->organization_id)->timezone;

        return TrainingSession::query()
            ->where('trainer_staff_id', $trainer->id)
            ->whereIn('status', TrainingSessionStatus::holding())
            ->startingBetween(CarbonImmutable::parse($startsOn->toDateString(), $timezone), CarbonImmutable::parse($endsOn->addDay()->toDateString(), $timezone))
            ->get();
    }

    /**
     * Whether the trainer has time off on the day.
     */
    public static function isOff(int $trainerStaffId, CarbonImmutable $day): bool
    {
        return static::query()->where('trainer_staff_id', $trainerStaffId)->covering($day)->exists();
    }

    /**
     * Time off covering the day.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function covering(Builder $query, CarbonImmutable $day): void
    {
        $query->where('starts_on', '<=', $day->toDateString())->where('ends_on', '>=', $day->toDateString());
    }

    /**
     * Time off not over yet.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function fromDay(Builder $query, CarbonImmutable $today): void
    {
        $query->where('ends_on', '>=', $today->toDateString());
    }

    /** @return BelongsTo<Staff, $this> */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'added_by_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'kind' => LeaveKind::class,
        ];
    }
}

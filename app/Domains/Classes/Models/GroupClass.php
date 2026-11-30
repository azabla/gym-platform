<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Domains\Classes\Events\GroupClassCancelled;
use App\Domains\Classes\Events\GroupClassChanged;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Policies\GroupClassPolicy;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Database\Factories\GroupClassFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One class on the timetable (ADR 0055): a class type at a branch, at a
 * moment stored in UTC, for so many minutes and places, with an optional
 * room and trainer. Made two weeks ahead from a weekly slot, or added on its
 * own; changed or cancelled on its own, telling its members.
 *
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $cancelled_at
 */
#[UseFactory(GroupClassFactory::class)]
#[UsePolicy(GroupClassPolicy::class)]
class GroupClass extends Model
{
    /** @use HasFactory<GroupClassFactory> */
    use BelongsToOrganization, HasFactory;

    /** The lengths a class can be, in minutes. */
    public const LENGTHS = [30, 45, 60, 75, 90, 120];

    /** The most places a class can have. */
    public const MOST_PLACES = 200;

    /**
     * Add a class on its own, not from the weekly timetable.
     *
     * @throws ClassRefused
     */
    public static function addOneOff(ClassType $classType, Branch $branch, ?Staff $trainer, CarbonImmutable $startsAt, int $minutes, int $capacity, ?string $room, CarbonImmutable $now): self
    {
        $refusal = static::refusalToRun($classType, $branch, $trainer, $minutes, $capacity) ?? ($startsAt->lessThanOrEqualTo($now) ? ClassRefused::startsInThePast() : null);

        if ($refusal !== null) {
            throw $refusal;
        }

        $groupClass = new self;
        $groupClass->forceFill([
            'organization_id' => $classType->organization_id,
            'class_type_id' => $classType->id,
            'branch_id' => $branch->id,
            'trainer_staff_id' => $trainer?->id,
            'starts_at' => $startsAt->utc(),
            'minutes' => $minutes,
            'capacity' => $capacity,
            'room' => self::tidy($room),
        ])->save();

        return $groupClass;
    }

    /**
     * Why a class can't be run so, or null when it can: a class type not
     * archived, a trainer (if any) who works at the branch, a length offered,
     * and from 1 to 200 places.
     */
    public static function refusalToRun(ClassType $classType, Branch $branch, ?Staff $trainer, int $minutes, int $capacity): ?ClassRefused
    {
        return match (true) {
            $classType->trashed() => ClassRefused::classTypeArchived(),
            $trainer !== null && ($trainer->role !== StaffRole::Trainer || $trainer->trashed() || ! $trainer->worksAt($branch)) => ClassRefused::notATrainer(),
            ! in_array($minutes, self::LENGTHS, true) => ClassRefused::unknownLength(),
            $capacity < 1 || $capacity > self::MOST_PLACES => ClassRefused::tooManyPlaces(self::MOST_PLACES),
            default => null,
        };
    }

    /**
     * Change the class on its own: its trainer, time, length, places or room.
     * Its booked members are told when it moves or its trainer changes. It
     * can't have fewer places than members booked.
     *
     * @throws ClassRefused
     */
    public function change(?Staff $trainer, CarbonImmutable $startsAt, int $minutes, int $capacity, ?string $room, CarbonImmutable $now): void
    {
        $booked = $this->bookedCount();
        $refusal = match (true) {
            $this->cancelled_at !== null => ClassRefused::alreadyCancelled(),
            $this->starts_at->lessThanOrEqualTo($now) => ClassRefused::alreadyStarted(),
            default => static::refusalToRun($this->classType()->withTrashed()->firstOrFail(), $this->branch, $trainer, $minutes, $capacity)
                ?? ($startsAt->lessThanOrEqualTo($now) ? ClassRefused::startsInThePast() : null)
                ?? ($capacity < $booked ? ClassRefused::fewerPlacesThanBooked($booked) : null),
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        DB::transaction(function () use ($trainer, $startsAt, $minutes, $capacity, $room): void {
            $moved = ! $this->starts_at->equalTo($startsAt) || $this->trainer_staff_id !== $trainer?->id;

            $this->forceFill([
                'trainer_staff_id' => $trainer?->id,
                'starts_at' => $startsAt->utc(),
                'minutes' => $minutes,
                'capacity' => $capacity,
                'room' => self::tidy($room),
            ])->save();

            if ($moved) {
                GroupClassChanged::dispatch($this);
            }
        });
    }

    /**
     * Cancel the class, with the reason why; its members are told.
     *
     * @throws ClassRefused
     */
    public function cancel(?Staff $by, string $reason, CarbonImmutable $now): void
    {
        if ($this->cancelled_at !== null) {
            throw ClassRefused::alreadyCancelled();
        }

        if ($this->starts_at->lessThanOrEqualTo($now)) {
            throw ClassRefused::alreadyStarted();
        }

        DB::transaction(function () use ($by, $reason, $now): void {
            $this->forceFill([
                'cancelled_at' => $now->utc(),
                'cancelled_by_staff_id' => $by?->id,
                'cancel_reason' => $reason,
            ])->save();

            GroupClassCancelled::dispatch($this);
        });
    }

    /**
     * How many members are booked (attending): none until booking is built.
     */
    public function bookedCount(): int
    {
        return 0;
    }

    /**
     * When the class ends.
     */
    public function endsAt(): CarbonImmutable
    {
        return $this->starts_at->addMinutes($this->minutes);
    }

    /**
     * Classes not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notCancelled(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * Classes starting within the moments, from the first up to the second.
     * Moments are compared in UTC, as they are stored.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function startingBetween(Builder $query, CarbonImmutable $from, CarbonImmutable $until): void
    {
        $query->where('starts_at', '>=', $from->utc())->where('starts_at', '<', $until->utc());
    }

    /**
     * The classes the staff member may see: at their branches, and only those
     * they teach for a trainer.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();

        $query->when($branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $branchIds))
            ->when($staff->role === StaffRole::Trainer, fn (Builder $query) => $query->where('trainer_staff_id', $staff->id));
    }

    private static function tidy(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }

    /** @return BelongsTo<ClassType, $this> */
    public function classType(): BelongsTo
    {
        return $this->belongsTo(ClassType::class)->withTrashed();
    }

    /** @return BelongsTo<ClassSchedule, $this> */
    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class, 'class_schedule_id');
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'minutes' => 'integer',
            'capacity' => 'integer',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}

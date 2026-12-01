<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Policies\ClassSchedulePolicy;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Database\Factories\ClassScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A weekly slot on the class timetable (ADR 0055): a class type at a branch
 * on a weekday at a time (the gym's), for so many minutes and places, with an
 * optional room and trainer, from a first day until a last one or until
 * stopped. Its classes are made two weeks ahead, never on a day the branch
 * is closed.
 *
 * @property int $weekday
 * @property string $starts_at
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property CarbonImmutable|null $stopped_at
 */
#[UseFactory(ClassScheduleFactory::class)]
#[UsePolicy(ClassSchedulePolicy::class)]
class ClassSchedule extends Model
{
    /** @use HasFactory<ClassScheduleFactory> */
    use BelongsToOrganization, HasFactory;

    /** How many days ahead classes are put on the timetable. */
    public const DAYS_AHEAD = 14;

    /**
     * Put the class on the weekly timetable, and make its classes for the
     * next two weeks.
     *
     * @throws ClassRefused
     */
    public static function start(ClassType $classType, Branch $branch, ?Staff $trainer, int $weekday, string $startsAt, int $minutes, int $capacity, ?string $room, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, Staff $createdBy, CarbonImmutable $now): self
    {
        $refusal = GroupClass::refusalToRun($classType, $branch, $trainer, $minutes, $capacity)
            ?? ($endsOn !== null && $endsOn->lessThan($startsOn) ? ClassRefused::datesOutOfOrder() : null);

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($classType, $branch, $trainer, $weekday, $startsAt, $minutes, $capacity, $room, $startsOn, $endsOn, $createdBy, $now): self {
            $schedule = new self;
            $schedule->forceFill([
                'organization_id' => $classType->organization_id,
                'class_type_id' => $classType->id,
                'branch_id' => $branch->id,
                'trainer_staff_id' => $trainer?->id,
                'weekday' => $weekday,
                'starts_at' => strlen($startsAt) === 5 ? "{$startsAt}:00" : $startsAt,
                'minutes' => $minutes,
                'capacity' => $capacity,
                'room' => $room === null || trim($room) === '' ? null : trim($room),
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'created_by_staff_id' => $createdBy->id,
            ])->save();

            $schedule->makeClassesAhead($now);

            return $schedule;
        });
    }

    /**
     * Take the slot off the timetable: no more classes are made, and its
     * classes still to come are cancelled, telling their members.
     *
     * @throws ClassRefused
     */
    public function stop(Staff $by, CarbonImmutable $now): void
    {
        if ($this->stopped_at !== null) {
            throw ClassRefused::alreadyStopped();
        }

        DB::transaction(function () use ($by, $now): void {
            $this->forceFill(['stopped_at' => $now->utc()])->save();

            $this->classes()->notCancelled()->where('starts_at', '>', $now->utc())->get()
                ->each(fn (GroupClass $groupClass) => $groupClass->cancel($by, 'Taken off the timetable.', $now));
        });
    }

    /**
     * Make the slot's classes for the days from today until two weeks ahead,
     * each once, from its first day to its last, never on a day the branch is
     * closed or at a time already past. Returns how many were made.
     */
    public function makeClassesAhead(CarbonImmutable $now): int
    {
        if ($this->stopped_at !== null) {
            return 0;
        }

        $gym = Organization::query()->findOrFail($this->organization_id);
        $today = $gym->today();
        $made = 0;

        for ($day = $today; $day->lessThan($today->addDays(self::DAYS_AHEAD)); $day = $day->addDay()) {
            $startsAt = CarbonImmutable::parse("{$day->toDateString()} {$this->starts_at}", $gym->timezone)->utc();

            if ($day->isoWeekday() !== $this->weekday || $day->lessThan($this->starts_on) || ($this->ends_on !== null && $day->greaterThan($this->ends_on))
                || $startsAt->lessThanOrEqualTo($now) || $this->branch->windowOn($day) === null
                || $this->classes()->where('starts_at', $startsAt)->exists()) {
                continue;
            }

            $groupClass = new GroupClass;
            $groupClass->forceFill([
                'organization_id' => $this->organization_id,
                'class_schedule_id' => $this->id,
                'class_type_id' => $this->class_type_id,
                'branch_id' => $this->branch_id,
                'trainer_staff_id' => $this->trainer_staff_id,
                'starts_at' => $startsAt,
                'minutes' => $this->minutes,
                'capacity' => $this->capacity,
                'room' => $this->room,
            ])->save();
            $made++;
        }

        return $made;
    }

    /**
     * Slots still on the timetable: not stopped, and not past their last day.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function running(Builder $query, CarbonImmutable $today): void
    {
        $query->whereNull('stopped_at')->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today->toDateString()));
    }

    /** @return HasMany<GroupClass, $this> */
    public function classes(): HasMany
    {
        return $this->hasMany(GroupClass::class);
    }

    /** @return BelongsTo<ClassType, $this> */
    public function classType(): BelongsTo
    {
        return $this->belongsTo(ClassType::class)->withTrashed();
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
            'weekday' => 'integer',
            'minutes' => 'integer',
            'capacity' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'stopped_at' => 'immutable_datetime',
        ];
    }
}

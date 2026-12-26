<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Domains\Classes\Events\GroupClassesNeedATrainer;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Policies\ClassSchedulePolicy;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Organizations\Trainers\BusyTime;
use App\Domains\Organizations\Trainers\TrainerCalendar;
use App\Domains\Shared\Dates\ReadableDate;
use Carbon\CarbonImmutable;
use Database\Factories\ClassScheduleFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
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

    /** How many days ahead a new slot's trainer is checked for clashes. */
    public const CLASH_CHECK_DAYS = 366;

    /**
     * Put the class on the weekly timetable, and make its classes for the
     * next two weeks.
     *
     * @throws ClassRefused
     */
    public static function start(ClassType $classType, Branch $branch, ?Staff $trainer, int $weekday, string $startsAt, int $minutes, int $capacity, ?string $room, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, Staff $createdBy, CarbonImmutable $now): self
    {
        $refusal = GroupClass::refusalToRun($classType, $branch, $trainer, $minutes, $capacity)
            ?? ($endsOn !== null && $endsOn->lessThan($startsOn) ? ClassRefused::datesOutOfOrder() : null)
            ?? static::refusalOfTheTrainer($branch, $trainer, $weekday, $startsAt, $minutes, $startsOn, $endsOn, $now);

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
     * Why the trainer can't take the slot (ADR 0056), or null when they can or
     * there is no trainer: on none of its days in the coming year may they
     * have a session or another class then, or be off. The refusal lists the
     * days.
     */
    public static function refusalOfTheTrainer(Branch $branch, ?Staff $trainer, int $weekday, string $startsAt, int $minutes, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, CarbonImmutable $now): ?ClassRefused
    {
        if ($trainer === null) {
            return null;
        }

        $gym = Organization::query()->findOrFail($branch->organization_id);
        $today = $gym->today();
        $firstDay = $startsOn->greaterThan($today) ? CarbonImmutable::parse($startsOn->toDateString()) : $today;
        $lastDay = $today->addDays(self::CLASH_CHECK_DAYS);
        $lastDay = $endsOn !== null && $endsOn->lessThan($lastDay) ? CarbonImmutable::parse($endsOn->toDateString()) : $lastDay;

        if ($lastDay->lessThan($firstDay)) {
            return null;
        }

        $calendar = app(TrainerCalendar::class);
        $daysOff = $calendar->daysOffBetween($trainer->id, $firstDay, $lastDay);
        $busy = $calendar->busyBetween($trainer->id, CarbonImmutable::parse($firstDay->toDateString(), $gym->timezone), CarbonImmutable::parse($lastDay->addDay()->toDateString(), $gym->timezone));
        $taken = [];

        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            $classStarts = CarbonImmutable::parse("{$day->toDateString()} {$startsAt}", $gym->timezone);

            if ($day->isoWeekday() !== $weekday || $classStarts->lessThanOrEqualTo($now) || $branch->windowOn($day) === null) {
                continue;
            }

            $classEnds = $classStarts->addMinutes($minutes);

            if (in_array($day->toDateString(), $daysOff, true) || collect($busy)->contains(fn (BusyTime $time): bool => $time->overlaps($classStarts, $classEnds))) {
                $taken[] = ReadableDate::short($day, app()->getLocale());
            }
        }

        return $taken === [] ? null : ClassRefused::trainerTakenOn($taken);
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
     * closed or at a time already past. A class falling on the trainer's day
     * off, or over a session of theirs, is made without a trainer, and the
     * branch's managers are asked to put someone else on (ADR 0056).
     * Returns how many were made. With a last day, none are made after it.
     */
    public function makeClassesAhead(CarbonImmutable $now, ?CarbonImmutable $lastDay = null): int
    {
        if ($this->stopped_at !== null) {
            return 0;
        }

        $gym = Organization::query()->findOrFail($this->organization_id);
        $today = $gym->today();
        $made = 0;
        $withoutTheTrainer = [];

        for ($day = $today; $day->lessThan($today->addDays(self::DAYS_AHEAD)); $day = $day->addDay()) {
            $startsAt = CarbonImmutable::parse("{$day->toDateString()} {$this->starts_at}", $gym->timezone)->utc();

            if ($day->isoWeekday() !== $this->weekday || $day->lessThan($this->starts_on) || ($this->ends_on !== null && $day->greaterThan($this->ends_on))
                || ($lastDay !== null && $day->greaterThan($lastDay))
                || $startsAt->lessThanOrEqualTo($now) || $this->branch->windowOn($day) === null
                || $this->classes()->where('starts_at', $startsAt)->exists()) {
                continue;
            }

            $trainerIsFree = $this->trainerFreeFor($day, $startsAt);
            $groupClass = new GroupClass;
            $groupClass->forceFill([
                'organization_id' => $this->organization_id,
                'class_schedule_id' => $this->id,
                'class_type_id' => $this->class_type_id,
                'branch_id' => $this->branch_id,
                'trainer_staff_id' => $trainerIsFree ? $this->trainer_staff_id : null,
                'starts_at' => $startsAt,
                'minutes' => $this->minutes,
                'capacity' => $this->capacity,
                'room' => $this->room,
            ])->save();
            $made++;

            if (! $trainerIsFree) {
                $withoutTheTrainer[] = $groupClass;
            }
        }

        if ($withoutTheTrainer !== [] && $this->trainer_staff_id !== null) {
            GroupClassesNeedATrainer::dispatch(new Collection($withoutTheTrainer), $this->trainer_staff_id);
        }

        return $made;
    }

    /**
     * The last day the gym's classes are still made for, once its platform
     * plan no longer includes them (ADR 0081): when the last class pass with
     * a class left, or membership with classes sold while it did, ends. Null
     * when nothing is left to use them.
     */
    public static function lastDayStillUsed(Organization $gym): ?CarbonImmutable
    {
        $today = $gym->today()->toDateString();
        $lastDayIncluded = app(Packages::class)->lastDayOf(Feature::Classes, $gym) ?? $gym->today();
        $soldUntil = CarbonImmutable::parse($lastDayIncluded->addDay()->toDateString(), $gym->timezone)->utc();
        $classTypes = ClassType::query()->get();

        $passes = ClassPass::query()->notCancelled()->where('ends_on', '>=', $today)->withClassCounts()->get()
            ->filter(fn (ClassPass $pass): bool => $pass->classesLeft() > 0);
        $memberships = Membership::query()->notCancelled()->where('ends_on', '>=', $today)->where('created_at', '<', $soldUntil)
            ->selectRaw('plan_id, max(ends_on) as ends_on')->groupBy('plan_id')->get()
            ->filter(fn (Membership $longest): bool => $classTypes->contains(fn (ClassType $classType): bool => $classType->isInPlan($longest->plan_id)));

        $lastDay = $passes->map(fn (ClassPass $pass): string => $pass->ends_on->toDateString())
            ->concat($memberships->map(fn (Membership $longest): string => $longest->ends_on->toDateString()))
            ->max();

        return is_string($lastDay) ? CarbonImmutable::parse($lastDay) : null;
    }

    /**
     * Whether the slot's trainer can teach its class on the day: not off, and
     * with nothing else then.
     */
    private function trainerFreeFor(CarbonImmutable $day, CarbonImmutable $startsAt): bool
    {
        if ($this->trainer_staff_id === null) {
            return true;
        }

        $calendar = app(TrainerCalendar::class);

        return ! $calendar->isOff($this->trainer_staff_id, $day)
            && $calendar->clashWith($this->trainer_staff_id, $startsAt, $startsAt->addMinutes($this->minutes), [BusyTime::SLOT.':'.$this->id]) === null;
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

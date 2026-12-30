<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shifts\Events\DaysChanged;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Policies\ShiftPolicy;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One staff member at one branch on one day (ADR 0079), from starts_at until
 * ends_at, in UTC; it may run into the next morning. Made from their week
 * (Rota), or added or changed by hand for that day alone. One taken off the
 * rota isn't expected, and stays so the week doesn't put it back.
 *
 * @property int $id
 * @property int $staff_id
 * @property int $branch_id
 * @property CarbonImmutable $day
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $changed_at
 * @property string|null $note
 * @property CarbonImmutable|null $taken_off_at
 * @property int|null $staff_time_off_id
 * @property CarbonImmutable|null $late_told_at
 * @property int|null $swapped_with_staff_id who took it, or whose it was (ADR 0085)
 */
#[UseFactory(ShiftFactory::class)]
#[UsePolicy(ShiftPolicy::class)]
class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * Set what the staff member works on one day instead of what their week
     * gives, "HH:MM" to "HH:MM" in the gym's time zone; nothing when they
     * don't work. Shifts that have started, and those that stay as they are,
     * are left alone.
     *
     * @param  list<array{branch_id: int, starts_at: string, ends_at: string}>  $hours
     *
     * @throws ShiftRefused
     */
    public static function setDay(Staff $staff, CarbonImmutable $day, array $hours, ?string $note, Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($staff, $day, $hours, $note, $by, $now): void {
            // The day's shifts are made first, as a changed day is then left alone.
            Rota::make($staff, $now);

            $refusal = static::refusalToSetDay($staff, $day, $hours, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $toCome = static::toComeOn($staff, $day, $now);
            $wanted = collect(self::windowsOn($staff, $day, $hours));
            $going = $toCome->reject(fn (self $shift): bool => $wanted->contains(fn (array $window): bool => $shift->isAt($window)));
            $new = $wanted->reject(fn (array $window): bool => $toCome->contains(fn (self $shift): bool => $shift->isAt($window)));

            if ($going->isEmpty() && $new->isEmpty()) {
                return;
            }

            foreach ($going as $shift) {
                $shift->changeByHand(['taken_off_at' => $now->utc()], $note, $by, $now);
            }

            foreach ($new as $window) {
                (new self)->changeByHand([...$window, 'organization_id' => $staff->organization_id, 'staff_id' => $staff->id, 'day' => $day->toDateString()], $note, $by, $now);
            }

            DaysChanged::dispatch($staff, $day, $day, $by);
        });
    }

    /**
     * Why the day can't be set to the hours, or null when it can: nobody is
     * moved into the past, too far ahead, to a branch they don't work at or
     * over another of their shifts, and trainers keep to their Trainer hours.
     *
     * @param  list<array{branch_id: int, starts_at: string, ends_at: string}>  $hours
     */
    public static function refusalToSetDay(Staff $staff, CarbonImmutable $day, array $hours, CarbonImmutable $now): ?ShiftRefused
    {
        $gym = Organization::query()->findOrFail($staff->organization_id);

        return match (true) {
            $staff->trashed() => ShiftRefused::staffArchived(),
            $staff->role === StaffRole::Trainer => ShiftRefused::trainersKeepTrainerHours(),
            $day->toDateString() < $gym->today()->toDateString() => ShiftRefused::inThePast('day'),
            $day->toDateString() > Rota::lastDay($gym)->toDateString() => ShiftRefused::tooFarAhead(intdiv(Rota::DAYS_AHEAD, 7)),
            Rota::isOff($staff, $day) => ShiftRefused::hasTimeOff(),
            default => self::refusalOfHours($staff, $day, $hours, $now),
        };
    }

    /**
     * The staff member's shifts on the day that haven't started: those
     * setDay() changes.
     *
     * @return Collection<int, self>
     */
    public static function toComeOn(Staff $staff, CarbonImmutable $day, CarbonImmutable $now): Collection
    {
        return self::query()->where('staff_id', $staff->id)->onTheRota()->onDays($day, $day)->where('starts_at', '>', $now->utc())->orderBy('starts_at')->get();
    }

    /**
     * The shift the staff member would clock in for now: the one going on, or
     * starting within two hours.
     */
    public static function nowOrSoon(Staff $staff, CarbonImmutable $now): ?self
    {
        return self::query()->with('branch')
            ->where('staff_id', $staff->id)
            ->onTheRota()
            ->where('ends_at', '>', $now->utc())
            ->where('starts_at', '<=', $now->addHours(ClockIn::HOURS_BEFORE_A_SHIFT)->utc())
            ->orderBy('starts_at')
            ->first();
    }

    /**
     * Take the shift off the rota: they aren't expected, or no longer count
     * as missing when it has passed. A trainer's shift still to come is
     * changed in their Trainer hours.
     *
     * @throws ShiftRefused
     */
    public function takeOff(?string $note, Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($note, $by, $now): void {
            Rota::lock($this->staff()->firstOrFail());
            $this->refresh();
            $refusal = $this->refusalToTakeOff($now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $this->changeByHand(['taken_off_at' => $now->utc()], $note, $by, $now);

            // One that is over was only put right, so there is nothing for them to know.
            if ($this->ends_at->greaterThan($now)) {
                DaysChanged::dispatch($this->staff()->firstOrFail(), $this->day, $this->day, $by);
            }
        });
    }

    public function refusalToTakeOff(CarbonImmutable $now): ?ShiftRefused
    {
        return match (true) {
            $this->taken_off_at !== null => ShiftRefused::alreadyTakenOff(),
            ! $this->hasStarted($now) && $this->staff()->firstOrFail()->role === StaffRole::Trainer => ShiftRefused::trainersKeepTrainerHours(),
            default => null,
        };
    }

    /**
     * Give each shift to the person beside it (ADR 0085): it goes off the
     * rota of whoever had it and onto theirs, both as changed by hand.
     *
     * @param  list<array{self, Staff}>  $shifts
     */
    public static function handOver(array $shifts, Staff $by, CarbonImmutable $now): void
    {
        $notes = array_map(fn (array $one): ?string => $one[0]->note, $shifts);

        // All go before any comes, as an exchange may be for the same hours.
        foreach ($shifts as [$shift, $to]) {
            $shift->changeByHand(['taken_off_at' => $now->utc(), 'swapped_with_staff_id' => $to->id], null, $by, $now);
        }

        foreach ($shifts as $index => [$shift, $to]) {
            (new self)->changeByHand([
                'organization_id' => $shift->organization_id,
                'staff_id' => $to->id,
                'branch_id' => $shift->branch_id,
                'day' => $shift->day->toDateString(),
                'starts_at' => $shift->starts_at,
                'ends_at' => $shift->ends_at,
                'swapped_with_staff_id' => $shift->staff_id,
            ], $notes[$index], $by, $now);
        }
    }

    /**
     * Undo what was changed by hand. A day still to come follows the week
     * again, so the shift itself may go; one that has started and was taken
     * off is put back.
     *
     * @throws ShiftRefused
     */
    public function undoChange(Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($by, $now): void {
            $staff = Rota::lock($this->staff()->firstOrFail());
            $this->refresh();

            if ($this->changed_at === null) {
                throw ShiftRefused::notChanged();
            }

            if (! $this->hasStarted($now)) {
                static::query()->where('staff_id', $this->staff_id)->onDays($this->day, $this->day)->whereNotNull('changed_at')->where('starts_at', '>', $now->utc())->delete();
                Rota::make($staff, $now);
                DaysChanged::dispatch($staff, $this->day, $this->day, $by);

                return;
            }

            if ($this->taken_off_at === null) {
                throw ShiftRefused::alreadyStarted();
            }

            $this->putBack();
        });
    }

    /**
     * Expect them on this shift after all.
     *
     * @throws ShiftRefused when they were given another at that time since
     */
    public function putBack(): void
    {
        if (static::anotherAt($this->staff_id, $this->starts_at, $this->ends_at, [$this->id]) !== null) {
            throw ShiftRefused::overlapsAnother('shift');
        }

        $this->forceFill([
            'taken_off_at' => null,
            'staff_time_off_id' => null,
            'changed_at' => null,
            'changed_by_staff_id' => null,
            'note' => null,
            'swapped_with_staff_id' => null,
        ])->save();
    }

    /**
     * How long it is, in minutes.
     */
    public function minutes(): int
    {
        return (int) $this->starts_at->diffInMinutes($this->ends_at);
    }

    public function hasStarted(CarbonImmutable $now): bool
    {
        return $this->starts_at->lessThanOrEqualTo($now);
    }

    public function overlaps(CarbonImmutable $startsAt, CarbonImmutable $endsAt): bool
    {
        return $this->starts_at->lessThan($endsAt) && $startsAt->lessThan($this->ends_at);
    }

    /**
     * The staff member's shift during the time, if any, but for those left
     * out.
     *
     * @param  list<int>  $exceptIds
     */
    public static function anotherAt(int $staffId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, array $exceptIds = []): ?self
    {
        return static::query()
            ->where('staff_id', $staffId)
            ->onTheRota()
            ->where('starts_at', '<', $endsAt->utc())
            ->where('ends_at', '>', $startsAt->utc())
            ->whereKeyNot($exceptIds)
            ->first();
    }

    /**
     * @param  list<array{branch_id: int, starts_at: string, ends_at: string}>  $hours
     */
    private static function refusalOfHours(Staff $staff, CarbonImmutable $day, array $hours, CarbonImmutable $now): ?ShiftRefused
    {
        $theirBranches = $staff->branchesWorkedAt()->modelKeys();
        $toCome = array_values(array_map(intval(...), static::toComeOn($staff, $day, $now)->modelKeys()));
        $windows = self::windowsOn($staff, $day, $hours);

        foreach ($windows as $index => $window) {
            $refusal = match (true) {
                StaffHour::time($hours[$index]['starts_at']) === StaffHour::time($hours[$index]['ends_at']) => ShiftRefused::lastsNoTime('shifts'),
                ! in_array($window['branch_id'], $theirBranches, true) => ShiftRefused::notAtTheirBranch('shifts'),
                $window['starts_at']->lessThan($now->startOfMinute()) => ShiftRefused::inThePast('shifts'),
                collect($windows)->skip($index + 1)->contains(fn (array $other): bool => $window['starts_at']->lessThan($other['ends_at']) && $other['starts_at']->lessThan($window['ends_at'])) => ShiftRefused::hoursOverlap('shifts'),
                static::anotherAt($staff->id, $window['starts_at'], $window['ends_at'], $toCome) !== null => ShiftRefused::overlapsAnother('shifts'),
                default => null,
            };

            if ($refusal !== null) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The hours on the day as moments, in UTC.
     *
     * @param  list<array{branch_id: int, starts_at: string, ends_at: string}>  $hours
     * @return list<array{branch_id: int, starts_at: CarbonImmutable, ends_at: CarbonImmutable}>
     */
    private static function windowsOn(Staff $staff, CarbonImmutable $day, array $hours): array
    {
        $timezone = Organization::query()->findOrFail($staff->organization_id)->timezone;

        return array_map(function (array $window) use ($day, $timezone): array {
            [$startsAt, $endsAt] = Rota::moments($day, $window['starts_at'], $window['ends_at'], $timezone);

            return ['branch_id' => $window['branch_id'], 'starts_at' => $startsAt, 'ends_at' => $endsAt];
        }, $hours);
    }

    /**
     * @param  array{branch_id: int, starts_at: CarbonImmutable, ends_at: CarbonImmutable}  $window
     */
    private function isAt(array $window): bool
    {
        return $this->branch_id === $window['branch_id'] && $this->starts_at->equalTo($window['starts_at']) && $this->ends_at->equalTo($window['ends_at']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function changeByHand(array $attributes, ?string $note, Staff $by, CarbonImmutable $now): void
    {
        $this->forceFill([
            'swapped_with_staff_id' => null,
            ...$attributes,
            'changed_at' => $now->utc(),
            'changed_by_staff_id' => $by->id,
            'note' => self::tidy($note),
        ])->save();
    }

    private static function tidy(?string $note): ?string
    {
        return $note === null || trim($note) === '' ? null : trim($note);
    }

    /**
     * Shifts they are expected on.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onTheRota(Builder $query): void
    {
        $query->whereNull('taken_off_at');
    }

    /**
     * Shifts starting on the days, the gym's, both included.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onDays(Builder $query, CarbonImmutable $firstDay, CarbonImmutable $lastDay): void
    {
        $query->whereBetween('day', [$firstDay->toDateString(), $lastDay->toDateString()]);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'changed_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function swappedWith(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'swapped_with_staff_id')->withTrashed();
    }

    /** @return BelongsTo<StaffTimeOff, $this> */
    public function timeOff(): BelongsTo
    {
        return $this->belongsTo(StaffTimeOff::class, 'staff_time_off_id');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'branch_id' => 'integer',
            'day' => 'immutable_date',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'changed_at' => 'immutable_datetime',
            'taken_off_at' => 'immutable_datetime',
            'staff_time_off_id' => 'integer',
            'late_told_at' => 'immutable_datetime',
            'swapped_with_staff_id' => 'integer',
        ];
    }
}

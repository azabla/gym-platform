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
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Database\Factories\ShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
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
 */
#[UseFactory(ShiftFactory::class)]
class Shift extends Model
{
    /** @use HasFactory<ShiftFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * Give the staff member an extra shift on the day, "HH:MM" to "HH:MM" in
     * the gym's time zone.
     *
     * @throws ShiftRefused
     */
    public static function add(Staff $staff, Branch $branch, CarbonImmutable $day, string $from, string $until, ?string $note, Staff $by, CarbonImmutable $now): self
    {
        return DB::transaction(function () use ($staff, $branch, $day, $from, $until, $note, $by, $now): self {
            // The day's other shifts are made first, as a changed day is then left alone.
            Rota::make($staff, $now);

            $refusal = static::refusalToAdd($staff, $branch, $day, $from, $until, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $shift = new self;
            $shift->forceFill(['organization_id' => $staff->organization_id, 'staff_id' => $staff->id, 'day' => $day->toDateString()]);
            $shift->putAt($branch, $from, $until, $note, $by, $now);
            DaysChanged::dispatch($staff, $shift->day, $shift->day, $by);

            return $shift;
        });
    }

    public static function refusalToAdd(Staff $staff, Branch $branch, CarbonImmutable $day, string $from, string $until, CarbonImmutable $now): ?ShiftRefused
    {
        if ($staff->trashed()) {
            return ShiftRefused::staffArchived();
        }

        if (Rota::isOff($staff, $day)) {
            return ShiftRefused::hasTimeOff();
        }

        return self::refusalToPut($staff, $branch, $day, $from, $until, $now);
    }

    /**
     * Change the branch or the hours of this shift alone. One that has
     * started keeps its hours; what was worked is on the clock-ins.
     *
     * @throws ShiftRefused
     */
    public function change(Branch $branch, string $from, string $until, ?string $note, Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($branch, $from, $until, $note, $by, $now): void {
            Rota::lock($this->staff()->firstOrFail());
            $this->refresh();
            $refusal = $this->refusalToChange($branch, $from, $until, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $this->putAt($branch, $from, $until, $note, $by, $now);
            DaysChanged::dispatch($this->staff()->firstOrFail(), $this->day, $this->day, $by);
        });
    }

    public function refusalToChange(Branch $branch, string $from, string $until, CarbonImmutable $now): ?ShiftRefused
    {
        return match (true) {
            $this->taken_off_at !== null => ShiftRefused::alreadyTakenOff(),
            $this->hasStarted($now) => ShiftRefused::alreadyStarted(),
            default => self::refusalToPut($this->staff()->firstOrFail(), $branch, $this->day, $from, $until, $now, $this),
        };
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

            $this->forceFill([
                'taken_off_at' => $now->utc(),
                'changed_at' => $now->utc(),
                'changed_by_staff_id' => $by->id,
                'note' => self::tidy($note),
            ])->save();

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
        if (static::anotherAt($this->staff_id, $this->starts_at, $this->ends_at, $this) !== null) {
            throw ShiftRefused::overlapsAnother();
        }

        $this->forceFill([
            'taken_off_at' => null,
            'staff_time_off_id' => null,
            'changed_at' => null,
            'changed_by_staff_id' => null,
            'note' => null,
        ])->save();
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
     * The staff member's other shift during the time, if any.
     */
    public static function anotherAt(int $staffId, CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?self $except = null): ?self
    {
        return static::query()
            ->where('staff_id', $staffId)
            ->onTheRota()
            ->where('starts_at', '<', $endsAt->utc())
            ->where('ends_at', '>', $startsAt->utc())
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->first();
    }

    /**
     * Why a shift can't be put at the branch and hours on the day, or null
     * when it can: nobody is moved into the past, too far ahead, to a branch
     * they don't work at or over another of their shifts, and trainers keep
     * to their Trainer hours.
     */
    private static function refusalToPut(Staff $staff, Branch $branch, CarbonImmutable $day, string $from, string $until, CarbonImmutable $now, ?self $except = null): ?ShiftRefused
    {
        $gym = Organization::query()->findOrFail($staff->organization_id);

        if ($staff->role === StaffRole::Trainer) {
            return ShiftRefused::trainersKeepTrainerHours();
        }

        if (! $staff->worksAt($branch)) {
            return ShiftRefused::notAtTheirBranch();
        }

        if (StaffHour::time($from) === StaffHour::time($until)) {
            return ShiftRefused::lastsNoTime();
        }

        if ($day->greaterThan(Rota::lastDay($gym))) {
            return ShiftRefused::tooFarAhead(intdiv(Rota::DAYS_AHEAD, 7));
        }

        [$startsAt, $endsAt] = Rota::moments($day, $from, $until, $gym->timezone);

        return match (true) {
            $startsAt->lessThan($now->startOfMinute()) => ShiftRefused::inThePast(),
            static::anotherAt($staff->id, $startsAt, $endsAt, $except) !== null => ShiftRefused::overlapsAnother(),
            default => null,
        };
    }

    private function putAt(Branch $branch, string $from, string $until, ?string $note, Staff $by, CarbonImmutable $now): void
    {
        $timezone = Organization::query()->findOrFail($this->organization_id)->timezone;
        [$startsAt, $endsAt] = Rota::moments($this->day, $from, $until, $timezone);

        $this->forceFill([
            'branch_id' => $branch->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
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
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shifts\Events\DaysChanged;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Days a staff member doesn't work (ADR 0079), such as sick or on leave: one
 * day or a range, both included, with an optional reason. Their shifts on
 * those days go. It can be recorded some days late, as when someone rang in
 * sick, and then a shift they missed no longer counts as missed. Trainers
 * have their own (ADR 0054).
 *
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property string|null $reason
 * @property LeaveKind|null $kind none when recorded before kinds were kept (ADR 0085)
 */
class StaffTimeOff extends Model
{
    use BelongsToOrganization;

    /** How many days back it can still be recorded. */
    public const DAYS_BACK = 31;

    /** The most days in one go. */
    public const MOST_DAYS = 366;

    protected $table = 'staff_time_off';

    /**
     * Give the staff member the days off. Shifts still to come on them are
     * removed, days changed by hand included; one that has started is taken
     * off the rota, and comes back if the time off is removed.
     *
     * @throws ShiftRefused
     */
    public static function add(Staff $staff, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?string $reason, Staff $addedBy, CarbonImmutable $now, LeaveKind $kind = LeaveKind::Other, bool $isTold = true): self
    {
        $refusal = static::refusalToAdd($staff, $startsOn, $endsOn);

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($staff, $startsOn, $endsOn, $reason, $addedBy, $now, $kind, $isTold): self {
            Rota::lock($staff);
            $workedMinutes = Rota::minutesPlanned($staff, $startsOn, $endsOn);

            $timeOff = new self;
            $timeOff->forceFill([
                'organization_id' => $staff->organization_id,
                'staff_id' => $staff->id,
                'starts_on' => $startsOn->toDateString(),
                'ends_on' => $endsOn->toDateString(),
                'reason' => $reason === null || trim($reason) === '' ? null : trim($reason),
                'kind' => $kind,
                'added_by_staff_id' => $addedBy->id,
            ])->save();
            LeaveDay::follow($staff, $startsOn, $endsOn, $workedMinutes);

            $theirs = fn (): Builder => Shift::query()->where('staff_id', $staff->id)->onDays($startsOn, $endsOn);
            $theirs()->where('starts_at', '>', $now->utc())->delete();
            $theirs()->onTheRota()->update(['taken_off_at' => $now->utc(), 'staff_time_off_id' => $timeOff->id]);

            Rota::make($staff, $now);

            // Whoever asked for it is told of the answer instead (ADR 0085).
            if ($isTold) {
                $timeOff->announce($endsOn, $addedBy);
            }

            return $timeOff;
        });
    }

    public static function refusalToAdd(Staff $staff, CarbonImmutable $startsOn, CarbonImmutable $endsOn): ?ShiftRefused
    {
        $today = Organization::query()->findOrFail($staff->organization_id)->today();

        return match (true) {
            $staff->trashed() => ShiftRefused::staffArchived(),
            $staff->role === StaffRole::Trainer => ShiftRefused::trainersKeepTrainerHours(),
            $endsOn->lessThan($startsOn) => ShiftRefused::datesOutOfOrder(),
            $startsOn->diffInDays($endsOn) >= self::MOST_DAYS => ShiftRefused::timeOffTooLong(self::MOST_DAYS),
            $startsOn->lessThan($today->subDays(self::DAYS_BACK)) => ShiftRefused::timeOffTooLongAgo(self::DAYS_BACK),
            default => null,
        };
    }

    /**
     * Remove the time off: they work on those days again, as their week says.
     */
    public function remove(Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($by, $now): void {
            $staff = $this->staff()->firstOrFail();
            Rota::lock($staff);

            foreach (Shift::query()->where('staff_time_off_id', $this->id)->get() as $shift) {
                // One they were given another shift over since stays off the rota.
                Shift::anotherAt($shift->staff_id, $shift->starts_at, $shift->ends_at, [$shift->id]) === null
                    ? $shift->putBack()
                    : $shift->forceFill(['staff_time_off_id' => null])->save();
            }

            $this->delete();
            // Days other time off still covers keep what they counted as worked.
            LeaveDay::follow($staff, $this->starts_on, $this->ends_on, []);

            Rota::make($staff, $now);
            // Their shifts after that aren't made yet.
            $this->announce($this->ends_on->min(Rota::lastDay($this->organization()->firstOrFail())), $by);
        });
    }

    /**
     * Tell of the days from today on; those that have passed change nothing
     * for them.
     */
    private function announce(CarbonImmutable $lastDay, Staff $by): void
    {
        $firstDay = $this->starts_on->max(CarbonImmutable::parse($this->organization()->firstOrFail()->today()->toDateString()));

        if ($lastDay->toDateString() >= $firstDay->toDateString()) {
            DaysChanged::dispatch($this->staff()->firstOrFail(), $firstDay, $lastDay, $by);
        }
    }

    /**
     * Time off with a day from the first through the last.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function overlapping(Builder $query, CarbonImmutable $firstDay, CarbonImmutable $lastDay): void
    {
        $query->where('starts_on', '<=', $lastDay->toDateString())->where('ends_on', '>=', $firstDay->toDateString());
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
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

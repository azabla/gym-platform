<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Organizations\Trainers\TrainersTimeOff;
use App\Domains\Shifts\Policies\LeavePolicy;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One day of leave that counts (ADR 0085): a day off the person would have
 * worked, and the minutes they would have. Kept as it was when the time off
 * was given, so a later change of their week doesn't change what they took.
 *
 * @property int $staff_id
 * @property CarbonImmutable $day
 * @property LeaveKind $kind
 * @property int $minutes
 */
#[UsePolicy(LeavePolicy::class)]
class LeaveDay extends Model
{
    use BelongsToOrganization;

    /**
     * Bring the person's leave on the days in line with the time off they
     * have now, after some was given or removed. Days already counted keep
     * their minutes.
     *
     * @param  array<string, int>  $workedMinutes  what they would have worked, from Rota::minutesPlanned() before their shifts went
     */
    public static function follow(Staff $staff, CarbonImmutable $firstDay, CarbonImmutable $lastDay, array $workedMinutes): void
    {
        DB::transaction(function () use ($staff, $firstDay, $lastDay, $workedMinutes): void {
            Rota::lock($staff);
            $kinds = self::kindsBetween($staff, $firstDay, $lastDay);
            $counted = static::query()->where('staff_id', $staff->id)->whereBetween('day', [$firstDay->toDateString(), $lastDay->toDateString()])->get();

            foreach ($counted as $leave) {
                $kind = $kinds[$leave->day->toDateString()] ?? null;
                $kind === null ? $leave->delete() : $leave->forceFill(['kind' => $kind])->save();
                unset($workedMinutes[$leave->day->toDateString()]);
            }

            foreach (array_intersect_key($workedMinutes, $kinds) as $day => $minutes) {
                (new self)->forceFill([
                    'organization_id' => $staff->organization_id,
                    'staff_id' => $staff->id,
                    'day' => $day,
                    'kind' => $kinds[$day],
                    'minutes' => $minutes,
                ])->save();
            }
        });
    }

    /**
     * What each day off is for, by the day, whichever kind of time off gives
     * it, as someone may have become a trainer or stopped being one.
     *
     * @return array<string, LeaveKind>
     */
    private static function kindsBetween(Staff $staff, CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $kinds = app(TrainersTimeOff::class)->kindsBetween($staff->id, $firstDay, $lastDay);

        foreach (StaffTimeOff::query()->where('staff_id', $staff->id)->whereNotNull('kind')->overlapping($firstDay, $lastDay)->orderBy('id')->get() as $timeOff) {
            for ($day = $timeOff->starts_on->max($firstDay); $day->lessThanOrEqualTo($timeOff->ends_on->min($lastDay)); $day = $day->addDay()) {
                if ($timeOff->kind !== null) {
                    $kinds[$day->toDateString()] = $timeOff->kind;
                }
            }
        }

        return $kinds;
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'day' => 'immutable_date',
            'kind' => LeaveKind::class,
            'minutes' => 'integer',
        ];
    }
}

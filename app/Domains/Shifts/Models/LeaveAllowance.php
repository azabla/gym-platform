<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Models;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What one person has of annual leave beside the gym's number (ADR 0085):
 * their own days every year, or extra days in one leave year, such as those
 * they didn't use the year before. What is left is worked out by
 * LeaveBalances, never here.
 *
 * @property int $staff_id
 * @property CarbonImmutable|null $extra_in_year_of null for the days every year
 * @property int $days
 */
class LeaveAllowance extends Model
{
    use BelongsToOrganization;

    public const MOST_DAYS = 60;

    /**
     * Give the person their own number of days every year, or the gym's
     * again when null, and extra days in one leave year, by its first day.
     */
    public static function setFor(Staff $person, ?int $daysAYear, int $extraDays, CarbonImmutable $yearStartsOn, CarbonImmutable $yearEndsOn, Staff $by): void
    {
        foreach ([$daysAYear ?? 0, $extraDays] as $days) {
            if ($days < 0 || $days > self::MOST_DAYS) {
                throw new InvalidArgumentException("{$days} isn't a number of days from 0 to ".self::MOST_DAYS.'.');
            }
        }

        DB::transaction(function () use ($person, $daysAYear, $extraDays, $yearStartsOn, $yearEndsOn, $by): void {
            Staff::query()->withTrashed()->whereKey($person->id)->lockForUpdate()->firstOrFail();
            $theirs = static::query()->where('staff_id', $person->id)->get();
            $yearly = $theirs->first(fn (self $one): bool => $one->extra_in_year_of === null);
            $extra = $theirs->filter(fn (self $one): bool => $one->extra_in_year_of?->betweenIncluded($yearStartsOn, $yearEndsOn) === true);

            if ($yearly?->days !== $daysAYear) {
                $yearly?->delete();
                $daysAYear === null ?: self::keep($person, null, $daysAYear, $by);
            }

            if ((int) $extra->sum('days') !== $extraDays) {
                $extra->each(fn (self $one): ?bool => $one->delete());
                $extraDays === 0 ?: self::keep($person, $yearStartsOn, $extraDays, $by);
            }
        });
    }

    private static function keep(Staff $person, ?CarbonImmutable $extraInYearOf, int $days, Staff $by): void
    {
        (new self)->forceFill([
            'organization_id' => $person->organization_id,
            'staff_id' => $person->id,
            'extra_in_year_of' => $extraInYearOf?->toDateString(),
            'days' => $days,
            'set_by_staff_id' => $by->id,
        ])->save();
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
            'extra_in_year_of' => 'immutable_date',
            'days' => 'integer',
        ];
    }
}

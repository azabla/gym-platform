<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Shared\EthiopianCalendar\Holiday;
use App\Domains\Shared\EthiopianCalendar\Holidays;
use App\Domains\Shared\EthiopianCalendar\PublicHoliday;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The day an Islamic public holiday falls on in a year, as announced (ADR
 * 0051). The same for every gym; platform admins correct it in the admin
 * panel when the day is announced.
 *
 * @property int $id
 * @property PublicHoliday $holiday
 * @property CarbonImmutable $date
 */
#[Fillable(['holiday', 'date'])]
class AnnouncedHoliday extends Model
{
    public static function announce(PublicHoliday $holiday, CarbonImmutable $date, User $by): self
    {
        return DB::transaction(function () use ($holiday, $date, $by): self {
            $announced = self::query()->create(['holiday' => $holiday, 'date' => $date]);
            PlatformLog::record(PlatformAction::HolidayAdded, $by, details: ['holiday' => $holiday->value, 'date' => $date]);

            return $announced;
        });
    }

    public function correct(PublicHoliday $holiday, CarbonImmutable $date, User $by): void
    {
        DB::transaction(function () use ($holiday, $date, $by): void {
            $changes = PlatformLog::changes(
                ['holiday' => $this->holiday->value, 'date' => $this->date],
                ['holiday' => $holiday->value, 'date' => $date],
            );

            if ($changes === []) {
                return;
            }

            $this->update(['holiday' => $holiday, 'date' => $date]);
            PlatformLog::record(PlatformAction::HolidayCorrected, $by, details: ['holiday' => $holiday->value, 'date' => $date, ...$changes]);
        });
    }

    public function remove(User $by): void
    {
        DB::transaction(function () use ($by): void {
            PlatformLog::record(PlatformAction::HolidayRemoved, $by, details: ['holiday' => $this->holiday->value, 'date' => $this->date]);
            $this->delete();
        });
    }

    /**
     * Every public holiday from the first day to the last, both included:
     * the ones worked out and the ones announced.
     *
     * @return list<Holiday>
     */
    public static function holidaysBetween(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $announced = self::query()
            ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
            ->orderBy('date')
            ->get()
            ->map(fn (self $row): Holiday => new Holiday($row->holiday, $row->date->toDateString()))
            ->all();

        return Holidays::between($from->toDateString(), $to->toDateString(), array_values($announced));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'holiday' => PublicHoliday::class,
            'date' => 'immutable_date',
        ];
    }
}

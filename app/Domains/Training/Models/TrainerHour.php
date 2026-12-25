<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Training\Events\TrainerHoursSet;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Policies\TrainerHourPolicy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One window of a trainer's working week (ADR 0054): a weekday (1 is Monday,
 * 7 is Sunday) at a branch, from and until a time on that day, as "HH:MM:SS"
 * in the gym's time zone. Sessions at the branch fit inside one of them; a
 * trainer without any can be booked whenever the branch is open.
 *
 * @property int $weekday
 * @property string $starts_at
 * @property string $ends_at
 */
#[UsePolicy(TrainerHourPolicy::class)]
class TrainerHour extends Model
{
    use BelongsToOrganization;

    /**
     * Replace the trainer's whole week. An empty week means no set hours: the
     * trainer can be booked whenever the branch is open again.
     *
     * @param  list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>  $week
     *
     * @throws TrainingRefused when a window is out of order, at a branch the trainer doesn't work at, or overlaps another
     */
    public static function setFor(Staff $trainer, array $week): void
    {
        $refusal = static::refusalToSet($trainer, $week);

        if ($refusal !== null) {
            throw $refusal;
        }

        DB::transaction(function () use ($trainer, $week): void {
            static::query()->where('trainer_staff_id', $trainer->id)->delete();

            foreach ($week as $window) {
                $hour = new self;
                $hour->forceFill([
                    'organization_id' => $trainer->organization_id,
                    'trainer_staff_id' => $trainer->id,
                    'branch_id' => $window['branch_id'],
                    'weekday' => $window['weekday'],
                    'starts_at' => self::time($window['starts_at']),
                    'ends_at' => self::time($window['ends_at']),
                ])->save();
            }

            TrainerHoursSet::dispatch($trainer);
        });
    }

    /**
     * Why the week can't be set, or null when it can: each window ends after
     * it starts, is at a branch the trainer works at, and doesn't overlap
     * another of the same day.
     *
     * @param  list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>  $week
     */
    public static function refusalToSet(Staff $trainer, array $week): ?TrainingRefused
    {
        foreach ($week as $index => $window) {
            $branch = Branch::query()->find($window['branch_id']);

            if ($window['weekday'] < 1 || $window['weekday'] > 7 || self::time($window['ends_at']) <= self::time($window['starts_at'])) {
                return TrainingRefused::hoursOutOfOrder();
            }

            if ($branch === null || ! $trainer->worksAt($branch)) {
                return TrainingRefused::hoursAtAnotherBranch();
            }

            foreach (array_slice($week, $index + 1) as $other) {
                if ($other['weekday'] === $window['weekday'] && self::time($other['starts_at']) < self::time($window['ends_at']) && self::time($window['starts_at']) < self::time($other['ends_at'])) {
                    return TrainingRefused::hoursOverlap();
                }
            }
        }

        return null;
    }

    /**
     * "07:00" or "07:00:00" as "07:00:00".
     */
    public static function time(string $time): string
    {
        return strlen($time) === 5 ? "{$time}:00" : $time;
    }

    /**
     * Minutes since midnight of a "HH:MM:SS" time; "24:00:00" is 1440.
     */
    public static function minutesOf(string $time): int
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time));

        return $hours * 60 + $minutes;
    }

    /** @return BelongsTo<Staff, $this> */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'weekday' => 'integer',
        ];
    }
}

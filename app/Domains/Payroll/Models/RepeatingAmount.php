<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\Policies\PayPolicy;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * An allowance added to someone's pay every month, or an amount taken off it,
 * until it is stopped (ADR 0086). It counts by itself: PaySheets adds it to
 * each month not approved yet. A month approved keeps what it had, so nothing
 * here changes one.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $staff_id
 * @property PayLineKind $kind
 * @property string $name
 * @property Money $amount
 * @property Money $untaxed
 * @property CarbonImmutable $first_month
 * @property CarbonImmutable|null $last_month
 * @property list<string> $months_left_out
 * @property int $set_by_staff_id
 * @property-read Staff $staff
 */
#[UsePolicy(PayPolicy::class)]
class RepeatingAmount extends Model
{
    use BelongsToOrganization;

    public const LONGEST_NAME = 60;

    /**
     * Start an allowance or a deduction in a month, for good or until its
     * last month.
     *
     * @param  Money  $untaxed  how much of an allowance no income tax is taken from
     *
     * @throws PayRefused
     */
    public static function start(Staff $person, PayLineKind $kind, string $name, Money $amount, Money $untaxed, CarbonImmutable $first, ?CarbonImmutable $last, Staff $by): self
    {
        $first = $first->startOfMonth();
        $last = $last?->startOfMonth();
        self::refuseAmounts($kind, $amount, $untaxed);

        if (trim($name) === '') {
            throw PayRefused::noName();
        }

        if ($person->trashed()) {
            throw PayRefused::staffArchived();
        }

        $gym = Organization::query()->findOrFail($person->organization_id);
        self::refuseAnOutOfRangeMonth($gym, $first);

        if ($last !== null && $last->lessThan($first)) {
            throw PayRefused::endsBeforeItStarts();
        }

        if (! app(Packages::class)->includes(Feature::StaffPay, $gym)) {
            throw PayRefused::notInPackage();
        }

        return DB::transaction(function () use ($person, $kind, $name, $amount, $untaxed, $first, $last, $by): self {
            self::lock($person->id);

            if (! isset(PayTerms::inMonth($first, [$person->id])[$person->id])) {
                throw PayRefused::notPaidHere();
            }

            self::refuseApprovedMonths($person->id, $first, $last);

            $started = new self;
            $started->forceFill([
                'organization_id' => $person->organization_id,
                'staff_id' => $person->id,
                'kind' => $kind,
                'name' => trim($name),
                'amount' => $amount,
                'untaxed_minor' => $untaxed->minor,
                'first_month' => $first,
                'last_month' => $last,
                'months_left_out' => [],
                'set_by_staff_id' => $by->id,
            ])->save();

            Activity::record(ActivityAction::RepeatingAmountStarted, $started, $by, null, [...$started->forTheLog(), 'last_month' => $last]);

            return $started;
        });
    }

    /**
     * Another amount from a month on. The months before keep the one they
     * had, so this returns the one that counts from then.
     *
     * @throws PayRefused
     */
    public function changeFrom(CarbonImmutable $month, Money $amount, Money $untaxed, Staff $by): self
    {
        $month = $month->startOfMonth();
        self::refuseAmounts($this->kind, $amount, $untaxed);
        $gym = Organization::query()->findOrFail($this->organization_id);

        if (! app(Packages::class)->includes(Feature::StaffPay, $gym)) {
            throw PayRefused::notInPackage();
        }

        return DB::transaction(function () use ($gym, $month, $amount, $untaxed, $by): self {
            $this->lockAndRefresh();

            if (! $this->runsIn($month)) {
                throw PayRefused::notRunningThen();
            }

            if (! $month->equalTo($this->first_month)) {
                self::refuseAnOutOfRangeMonth($gym, $month);
            }

            self::refuseApprovedMonths($this->staff_id, $month, $this->last_month);
            $was = $this->amount;
            $changed = $this;

            if ($month->greaterThan($this->first_month)) {
                $changed = $this->replicate();
                $changed->first_month = $month;
                $changed->months_left_out = self::from($month, $this->months_left_out);
                $this->forceFill([
                    'last_month' => $month->subMonth(),
                    'months_left_out' => array_values(array_diff($this->months_left_out, $changed->months_left_out)),
                ])->save();
            }

            $changed->forceFill(['amount' => $amount, 'untaxed_minor' => $untaxed->minor, 'set_by_staff_id' => $by->id])->save();
            Activity::record(ActivityAction::RepeatingAmountChanged, $changed, $by, null, [...$changed->forTheLog(), 'first_month' => $month, 'was' => $was]);

            return $changed;
        });
    }

    /**
     * Say its last month, or none to carry on. A last month before its first
     * takes it away altogether, for one started by mistake.
     *
     * @throws PayRefused when a month approved already would change
     */
    public function stopAfter(?CarbonImmutable $last, Staff $by): void
    {
        $last = $last?->startOfMonth();

        DB::transaction(function () use ($last, $by): void {
            $this->lockAndRefresh();
            $was = $this->last_month;

            if ($last === null ? $was === null : $was !== null && $last->equalTo($was)) {
                return;
            }

            // The months it stops counting in, or starts to.
            $from = match (true) {
                $last === null => $was->addMonth(),
                $was === null, $last->lessThan($was) => $last->addMonth(),
                default => $was->addMonth(),
            };
            self::refuseApprovedMonths($this->staff_id, $this->first_month->max($from), match (true) {
                $last === null, $was === null => null,
                default => $last->max($was),
            });

            Activity::record(ActivityAction::RepeatingAmountStopped, $this, $by, null, [
                ...$this->forTheLog(),
                'last_month' => $last,
                'taken_away' => $last !== null && $last->lessThan($this->first_month),
            ]);

            if ($last !== null && $last->lessThan($this->first_month)) {
                $this->delete();

                return;
            }

            $this->forceFill([
                'last_month' => $last,
                'months_left_out' => $last === null ? $this->months_left_out : array_values(array_diff($this->months_left_out, self::from($last->addMonth(), $this->months_left_out))),
            ])->save();
        });
    }

    /**
     * Don't count it in a single month.
     *
     * @throws PayRefused
     */
    public function leaveOut(CarbonImmutable $month): void
    {
        $this->countIn($month, false);
    }

    /**
     * Count it again in a month it was left out of.
     *
     * @throws PayRefused
     */
    public function putBack(CarbonImmutable $month): void
    {
        $this->countIn($month, true);
    }

    /**
     * Whether it runs in the month, left out of it or not.
     */
    public function runsIn(CarbonImmutable $month): bool
    {
        $month = $month->startOfMonth();

        return $month->greaterThanOrEqualTo($this->first_month) && ($this->last_month === null || $month->lessThanOrEqualTo($this->last_month));
    }

    public function isLeftOutOf(CarbonImmutable $month): bool
    {
        return in_array($month->startOfMonth()->toDateString(), $this->months_left_out, true);
    }

    /**
     * What counts in the month for each person, by staff id, in the order
     * they were started.
     *
     * @param  list<int>  $staffIds
     * @return array<int, list<self>>
     */
    public static function inMonth(CarbonImmutable $month, array $staffIds): array
    {
        $month = $month->startOfMonth();
        $amounts = [];

        $running = self::query()
            ->whereIn('staff_id', $staffIds)
            ->where('first_month', '<=', $month->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('last_month')->orWhere('last_month', '>=', $month->toDateString()))
            ->orderBy('id')
            ->get();

        foreach ($running as $amount) {
            if (! $amount->isLeftOutOf($month)) {
                $amounts[$amount->staff_id][] = $amount;
            }
        }

        return $amounts;
    }

    /**
     * The person's that run in the month but are left out of it.
     *
     * @return list<self>
     */
    public static function leftOutOf(CarbonImmutable $month, int $staffId): array
    {
        return array_values(self::query()
            ->where('staff_id', $staffId)
            ->whereJsonContains('months_left_out', $month->startOfMonth()->toDateString())
            ->orderBy('id')
            ->get()
            ->all());
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /**
     * @throws PayRefused
     */
    private function countIn(CarbonImmutable $month, bool $counts): void
    {
        $month = $month->startOfMonth();

        DB::transaction(function () use ($month, $counts): void {
            $this->lockAndRefresh();

            if (! $this->runsIn($month)) {
                throw PayRefused::notRunningThen();
            }

            self::refuseApprovedMonths($this->staff_id, $month, $month);
            $others = array_diff($this->months_left_out, [$month->toDateString()]);
            $this->forceFill(['months_left_out' => array_values($counts ? $others : [...$others, $month->toDateString()])])->save();
        });
    }

    /**
     * @return array<string, scalar|Money|CarbonImmutable|null>
     */
    private function forTheLog(): array
    {
        return [
            'person' => $this->staff->user->name,
            'name' => $this->name,
            'kind' => $this->kind->value,
            'amount' => $this->amount,
            'untaxed' => $this->untaxed->isZero() ? null : $this->untaxed,
            'first_month' => $this->first_month,
        ];
    }

    private function lockAndRefresh(): void
    {
        self::lock($this->staff_id);
        $this->refresh();
    }

    /**
     * One change at a time for a person, with their pay.
     */
    private static function lock(int $staffId): void
    {
        Staff::query()->withTrashed()->whereKey($staffId)->lockForUpdate()->first();
    }

    /**
     * Those of the months from this one on.
     *
     * @param  list<string>  $months
     * @return list<string>
     */
    private static function from(CarbonImmutable $month, array $months): array
    {
        return array_values(array_filter($months, fn (string $one): bool => $one >= $month->toDateString()));
    }

    private static function refuseAmounts(PayLineKind $kind, Money $amount, Money $untaxed): void
    {
        if (! $kind->isRepeating() || ! $amount->isPositive()) {
            throw PayRefused::amountNotAboveZero();
        }

        if ($untaxed->isNegative() || $untaxed->isGreaterThan($kind === PayLineKind::Allowance ? $amount : Money::zero())) {
            throw PayRefused::untaxedMoreThanTheAmount();
        }
    }

    /**
     * @param  CarbonImmutable|null  $last  none for every month after
     */
    private static function refuseApprovedMonths(int $staffId, CarbonImmutable $first, ?CarbonImmutable $last): void
    {
        if (MonthPay::anyApproved($staffId, $first, $last?->addMonth())) {
            throw PayRefused::monthsApproved();
        }
    }

    private static function refuseAnOutOfRangeMonth(Organization $gym, CarbonImmutable $month): void
    {
        $earliest = PayTerms::earliestStart($gym);
        $latest = PayTerms::latestStart($gym);

        if ($month->lessThan($earliest)) {
            throw PayRefused::startsTooEarly(ReadableDate::short($earliest, app()->getLocale()));
        }

        if ($month->greaterThan($latest)) {
            throw PayRefused::startsTooLate(ReadableDate::short($latest, app()->getLocale()));
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'staff_id' => 'integer',
            'kind' => PayLineKind::class,
            'amount' => AsMoney::class.':amount_minor,currency',
            'untaxed' => AsMoney::class.':untaxed_minor,currency',
            'first_month' => 'immutable_date',
            'last_month' => 'immutable_date',
            'months_left_out' => 'array',
            'set_by_staff_id' => 'integer',
        ];
    }
}

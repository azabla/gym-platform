<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\StaffPayExpense;
use App\Domains\Billing\Models\Expense;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Events\AdvanceGiven;
use App\Domains\Payroll\Exceptions\PayRefused;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Policies\PayPolicy;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Pay given before it was earned (ADR 0080), taken back in equal parts over
 * some months. It is an expense the day it is given. What is left of a
 * person's advances is never stored: it is what they were given less what
 * their approved months took back, all their advances together.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $staff_id
 * @property Money $amount
 * @property CarbonImmutable $given_on
 * @property PaymentMethod $method
 * @property string|null $reference
 * @property string|null $note
 * @property int $months
 * @property CarbonImmutable $first_month
 * @property int $given_by_staff_id
 * @property int $expense_id
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $cancel_reason
 * @property-read Staff $staff
 */
#[UsePolicy(PayPolicy::class)]
class SalaryAdvance extends Model
{
    use BelongsToOrganization;

    public const MOST_MONTHS = 12;

    /**
     * Give the person an advance, taken back from the month it is given in,
     * or the first after it whose pay isn't approved yet.
     *
     * @throws PayRefused
     */
    public static function give(Staff $person, Money $amount, int $months, PaidHow $how, Staff $by, ?string $note = null): self
    {
        if (! $amount->isPositive()) {
            throw PayRefused::amountNotAboveZero();
        }

        if ($months < 1 || $months > self::MOST_MONTHS) {
            throw PayRefused::tooManyMonths(self::MOST_MONTHS);
        }

        if ($person->trashed()) {
            throw PayRefused::staffArchived();
        }

        if (! app(Packages::class)->includes(Feature::StaffPay, Organization::query()->findOrFail($person->organization_id))) {
            throw PayRefused::notInPackage();
        }

        return DB::transaction(function () use ($person, $amount, $months, $how, $by, $note): self {
            Staff::query()->whereKey($person->id)->lockForUpdate()->first();
            $month = $how->on->startOfMonth();

            if (! isset(PayTerms::inMonth(Organization::query()->findOrFail($person->organization_id)->today(), [$person->id])[$person->id])) {
                throw PayRefused::notPaidHereNow();
            }

            while (MonthPay::anyApproved($person->id, $month, $month->addMonth())) {
                $month = $month->addMonth();
            }

            $advance = new self;
            $advance->forceFill([
                'organization_id' => $person->organization_id,
                'staff_id' => $person->id,
                'amount' => $amount,
                'given_on' => $how->on,
                'method' => $how->method,
                'reference' => $how->reference,
                'note' => $note === null || trim($note) === '' ? null : trim($note),
                'months' => $months,
                'first_month' => $month,
                'given_by_staff_id' => $by->id,
                'expense_id' => Expense::recordStaffPay($by, StaffPayExpense::Advance, $how->on->startOfMonth(), $amount, $how->on, $how->method, $how->reference)->id,
            ])->save();

            Activity::record(ActivityAction::AdvanceGiven, $advance, $by, null, [
                'person' => $person->user->name,
                'amount' => $amount,
                'method' => $how->method->value,
                'given_on' => $how->on,
                'months' => $months,
            ]);
            AdvanceGiven::dispatch($advance, $by);

            return $advance;
        });
    }

    /**
     * Cancel an advance recorded by mistake, unless some of it was taken
     * back already: its expense is voided and it is no longer owed.
     *
     * @throws PayRefused
     */
    public function cancel(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw PayRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            Staff::query()->withTrashed()->whereKey($this->staff_id)->lockForUpdate()->first();
            $this->refresh();

            if ($this->cancelled_at !== null) {
                throw PayRefused::advanceAlreadyCancelled();
            }

            if (self::leftOf([$this->staff_id])[$this->staff_id]->isLessThan($this->amount)) {
                throw PayRefused::advanceTakenBack();
            }

            $this->forceFill(['cancelled_at' => CarbonImmutable::now(), 'cancelled_by_staff_id' => $by->id, 'cancel_reason' => trim($reason)])->save();
            Expense::query()->findOrFail($this->expense_id)->voidStaffPay($by, $reason);

            Activity::record(ActivityAction::AdvanceCancelled, $this, $by, null, [
                'person' => $this->staff->user->name,
                'amount' => $this->amount,
                'reason' => trim($reason),
            ]);
        });
    }

    /**
     * What is left of each person's advances to take back.
     *
     * @param  list<int>  $staffIds
     * @return array<int, Money> by staff id, zero when they have none
     */
    public static function leftOf(array $staffIds): array
    {
        return self::owed($staffIds, fn (self $advance): Money => $advance->amount);
    }

    /**
     * What each person's advances should have given back by the end of the
     * month, less what was: the month's part, and any part a month before it
     * left out.
     *
     * @param  list<int>  $staffIds
     * @return array<int, Money> by staff id, zero when nothing is due
     */
    public static function dueBy(CarbonImmutable $month, array $staffIds): array
    {
        return self::owed($staffIds, fn (self $advance): Money => $advance->dueInAllBy($month));
    }

    /**
     * How much of it is due back by the end of the month, in all.
     */
    private function dueInAllBy(CarbonImmutable $month): Money
    {
        $parts = min($this->months, max(0, (int) $this->first_month->diffInMonths($month->startOfMonth()) + 1));

        return $month->startOfMonth()->lessThan($this->first_month)
            ? Money::zero($this->amount->currency)
            : array_reduce(array_slice($this->amount->allocate(...array_fill(0, $this->months, 1)), 0, $parts), fn (Money $sum, Money $part): Money => $sum->add($part), Money::zero($this->amount->currency));
    }

    /**
     * @param  list<int>  $staffIds
     * @param  callable(self): Money  $counting
     * @return array<int, Money>
     */
    private static function owed(array $staffIds, callable $counting): array
    {
        $owed = array_fill_keys($staffIds, Money::zero());

        foreach (self::query()->running()->whereIn('staff_id', $staffIds)->get() as $advance) {
            $owed[$advance->staff_id] = $owed[$advance->staff_id]->add($counting($advance));
        }

        $takenBack = MonthPayLine::query()
            ->join('month_pays', 'month_pays.id', '=', 'month_pay_lines.month_pay_id')
            ->whereNotNull('month_pays.approved_at')
            ->where('month_pay_lines.kind', PayLineKind::Advance)
            ->whereIn('month_pays.staff_id', $staffIds)
            ->groupBy('month_pays.staff_id')
            ->selectRaw('month_pays.staff_id, SUM(month_pay_lines.amount_minor) AS taken_minor')
            ->toBase()
            ->pluck('taken_minor', 'staff_id');

        foreach ($owed as $staffId => $amount) {
            // Lines take it back as amounts below zero.
            $owed[$staffId] = Money::ofMinor(max(0, $amount->minor + (int) ($takenBack[$staffId] ?? 0)));
        }

        return $owed;
    }

    /**
     * Advances not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function running(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'given_by_staff_id')->withTrashed();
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
            'amount' => AsMoney::class.':amount_minor,currency',
            'given_on' => 'immutable_date',
            'method' => PaymentMethod::class,
            'months' => 'integer',
            'first_month' => 'immutable_date',
            'given_by_staff_id' => 'integer',
            'expense_id' => 'integer',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}

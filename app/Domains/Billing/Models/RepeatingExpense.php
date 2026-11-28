<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Policies\RepeatingExpensePolicy;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * An expense the gym pays every month, such as rent or a salary (ADR 0047):
 * recorded by itself on its day of the month, from its first day until it
 * ends or is stopped. A change applies from the next month; what was already
 * recorded stays as it was, and can be voided like any expense.
 *
 * @property int|null $branch_id
 * @property int $expense_category_id
 * @property Money $amount
 * @property PaymentMethod $method
 * @property string|null $payee
 * @property string|null $note
 * @property int $day_of_month
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property CarbonImmutable|null $last_recorded_on
 * @property int $created_by_staff_id
 * @property CarbonImmutable|null $stopped_at
 * @property-read ExpenseCategory $category
 * @property-read Branch|null $branch
 */
#[UsePolicy(RepeatingExpensePolicy::class)]
class RepeatingExpense extends Model
{
    use BelongsToOrganization;

    /** How far back a missed month is still recorded, in months. */
    public const CATCH_UP_MONTHS = 2;

    /** Repeating expenses are recorded from this hour where the gym is. */
    public const FROM_HOUR = 6;

    /**
     * Start an expense that repeats monthly on a day (1 to 28), from a first
     * day (today or later) to an end, if any.
     *
     * @throws ExpenseRefused when it couldn't be recorded by the staff member
     */
    public static function start(Staff $by, ExpenseCategory $category, Money $amount, PaymentMethod $method, ?Branch $branch, int $dayOfMonth, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn = null, ?string $payee = null, ?string $note = null): self
    {
        $refusal = Expense::refusalToRecord($by, $category, $amount, $method, $branch);

        if ($refusal !== null) {
            throw $refusal;
        }

        if ($dayOfMonth < 1 || $dayOfMonth > 28) {
            throw ExpenseRefused::dayOfMonth();
        }

        if ($endsOn !== null && $endsOn->lessThan($startsOn)) {
            throw ExpenseRefused::endsBeforeItStarts();
        }

        return DB::transaction(function () use ($by, $category, $amount, $method, $branch, $dayOfMonth, $startsOn, $endsOn, $payee, $note): self {
            $repeating = new self;
            $repeating->forceFill([
                'organization_id' => $by->organization_id,
                'branch_id' => $branch?->getKey(),
                'expense_category_id' => $category->getKey(),
                'amount' => $amount,
                'method' => $method,
                'payee' => blank($payee) ? null : trim((string) $payee),
                'note' => blank($note) ? null : trim((string) $note),
                'day_of_month' => $dayOfMonth,
                'starts_on' => $startsOn,
                'ends_on' => $endsOn,
                'created_by_staff_id' => $by->getKey(),
            ])->save();

            Activity::record(ActivityAction::RepeatingExpenseStarted, $repeating, $by, $branch?->getKey(), [
                'category' => $category->displayName(),
                'amount' => $amount,
                'day' => $dayOfMonth,
                'starts_on' => $startsOn,
            ]);

            return $repeating;
        });
    }

    /**
     * Change the amount, who is paid or the note, from the next month on.
     *
     * @throws ExpenseRefused when the amount isn't positive
     */
    public function change(Staff $by, Money $amount, ?string $payee, ?string $note): void
    {
        if (! $amount->isPositive()) {
            throw ExpenseRefused::nothingSpent();
        }

        DB::transaction(function () use ($by, $amount, $payee, $note): void {
            $was = $this->amount;
            $this->forceFill(['amount' => $amount, 'payee' => blank($payee) ? null : trim((string) $payee), 'note' => blank($note) ? null : trim((string) $note)])->save();

            Activity::record(ActivityAction::RepeatingExpenseChanged, $this, $by, $this->branch_id, [
                'category' => $this->category->displayName(),
                'from' => $was,
                'to' => $amount,
            ], flagged: ! $was->equals($amount));
        });
    }

    /**
     * Stop it: nothing more is recorded. What was recorded stays.
     */
    public function stop(Staff $by): void
    {
        if ($this->stopped_at !== null) {
            return;
        }

        DB::transaction(function () use ($by): void {
            $this->forceFill(['stopped_at' => CarbonImmutable::now(), 'stopped_by_staff_id' => $by->getKey()])->save();

            Activity::record(ActivityAction::RepeatingExpenseStopped, $this, $by, $this->branch_id, [
                'category' => $this->category->displayName(),
                'amount' => $this->amount,
            ]);
        });
    }

    /**
     * Record each month due for the gym's repeating expenses, from 06:00
     * where it is: today's, and any missed in the last 2 months. Each month
     * is recorded once.
     *
     * @return int how many expenses were recorded
     */
    public static function recordDue(Organization $gym): int
    {
        if (CarbonImmutable::now($gym->timezone)->hour < self::FROM_HOUR) {
            return 0;
        }

        $today = $gym->today();
        $recorded = 0;

        foreach (self::query()->running()->where('organization_id', $gym->getKey())->get() as $repeating) {
            foreach ($repeating->daysDueBy($today) as $day) {
                $recorded += (int) DB::transaction(function () use ($repeating, $day): bool {
                    $locked = self::query()->lockForUpdate()->findOrFail($repeating->getKey());

                    if ($locked->last_recorded_on !== null && ! $day->greaterThan($locked->last_recorded_on)) {
                        return false;
                    }

                    Expense::recordRepeating($locked, $day);
                    $locked->forceFill(['last_recorded_on' => $day])->save();

                    return true;
                });
            }
        }

        return $recorded;
    }

    /**
     * Its days of the month that have come and aren't recorded yet, oldest
     * first, no further back than the catch-up allows.
     *
     * @return list<CarbonImmutable>
     */
    public function daysDueBy(CarbonImmutable $today): array
    {
        $from = $this->starts_on->max($today->subMonthsNoOverflow(self::CATCH_UP_MONTHS));

        if ($this->last_recorded_on !== null) {
            $from = $from->max($this->last_recorded_on->addDay());
        }

        $until = $this->ends_on === null ? $today : $this->ends_on->min($today);
        $days = [];

        for ($month = $from->startOfMonth(); ! $month->greaterThan($until); $month = $month->addMonthNoOverflow()) {
            $day = $month->setDay($this->day_of_month);

            if (! $day->lessThan($from) && ! $day->greaterThan($until)) {
                $days[] = $day;
            }
        }

        return $days;
    }

    /**
     * The next day it will be recorded, or null when it won't be again.
     */
    public function nextOn(CarbonImmutable $today): ?CarbonImmutable
    {
        if ($this->stopped_at !== null) {
            return null;
        }

        $from = $this->starts_on->max($today);

        if ($this->last_recorded_on !== null) {
            $from = $from->max($this->last_recorded_on->addDay());
        }

        $next = $from->setDay($this->day_of_month);
        $next = $next->lessThan($from) ? $from->startOfMonth()->addMonthNoOverflow()->setDay($this->day_of_month) : $next;

        return $this->ends_on !== null && $next->greaterThan($this->ends_on) ? null : $next;
    }

    /**
     * Repeating expenses not stopped.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function running(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }

    /**
     * The repeating expenses a staff member sees, as for expenses.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();
        $seesTheWholeGym = in_array($staff->role, Expense::ROLES_FOR_THE_WHOLE_GYM, true);

        $query->where(function (Builder $query) use ($branchIds, $seesTheWholeGym): void {
            if ($branchIds === null) {
                $query->whereNotNull('branch_id');
            } else {
                $query->whereIn('branch_id', $branchIds);
            }

            if ($seesTheWholeGym) {
                $query->orWhereNull('branch_id');
            }
        });
    }

    /** @return BelongsTo<ExpenseCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'expense_category_id')->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return HasMany<Expense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'branch_id' => 'integer',
            'expense_category_id' => 'integer',
            'amount' => AsMoney::class.':amount_minor,currency',
            'method' => PaymentMethod::class,
            'day_of_month' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'last_recorded_on' => 'immutable_date',
            'created_by_staff_id' => 'integer',
            'stopped_at' => 'immutable_datetime',
        ];
    }
}

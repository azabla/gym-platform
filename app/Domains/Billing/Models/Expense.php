<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\StaffPayExpense;
use App\Domains\Billing\Exceptions\ExpenseRefused;
use App\Domains\Billing\Policies\ExpensePolicy;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Money the gym spent (ADR 0047): on a category, at a branch or for the whole
 * gym, on the gym's date it was paid, how and to whom. A mistake is voided
 * with a reason and stays listed, no longer counted. Profit is money taken
 * less what was spent, each by the day it was paid. A cash expense at a
 * branch may be paid from the drawer (ADR 0067): it then comes off the cash
 * count of the staff member who recorded it there. Receptionists record
 * only that, today, and see only theirs (ADR 0068).
 *
 * @property int|null $branch_id
 * @property int $expense_category_id
 * @property Money $amount
 * @property CarbonImmutable $paid_on
 * @property PaymentMethod $method
 * @property bool $from_drawer
 * @property int|null $cash_count_id
 * @property string|null $payee
 * @property string|null $reference
 * @property string|null $note
 * @property string|null $receipt_path
 * @property int|null $recorded_by_staff_id
 * @property int|null $repeating_expense_id
 * @property CarbonImmutable|null $voided_at
 * @property string|null $void_reason
 * @property StaffPayExpense|null $staff_pay_kind
 * @property CarbonImmutable|null $staff_pay_month
 * @property-read ExpenseCategory $category
 * @property-read Branch|null $branch
 * @property-read Staff|null $recordedBy
 * @property-read Staff|null $voidedBy
 */
#[UseFactory(ExpenseFactory::class)]
#[UsePolicy(ExpensePolicy::class)]
class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use BelongsToOrganization, HasFactory;

    /** The roles that record expenses for the whole gym, not one branch. */
    public const ROLES_FOR_THE_WHOLE_GYM = [StaffRole::Owner, StaffRole::Accountant];

    /**
     * Record what was spent. A branch must be one the staff member works at;
     * no branch means the whole gym, which only owners and accountants record.
     * Logged in the money log, flagged when dated before today (ADR 0046).
     *
     * @throws ExpenseRefused when the amount, day, branch, category or method isn't allowed
     */
    public static function record(
        Staff $by,
        ExpenseCategory $category,
        Money $amount,
        CarbonImmutable $paidOn,
        PaymentMethod $method,
        ?Branch $branch,
        ?string $payee = null,
        ?string $reference = null,
        ?string $note = null,
        bool $fromDrawer = false,
    ): self {
        $today = Organization::query()->findOrFail($by->organization_id)->today();
        $refusal = self::refusalToRecord($by, $category, $amount, $method, $branch)
            ?? ($paidOn->greaterThan($today) ? ExpenseRefused::paidInTheFuture() : null)
            ?? ($by->role === StaffRole::Receptionist && (! $fromDrawer || $method !== PaymentMethod::Cash) ? ExpenseRefused::receptionistsPayOnlyFromTheDrawer() : null)
            ?? ($by->role === StaffRole::Receptionist && ! $paidOn->equalTo($today) ? ExpenseRefused::receptionistsPayToday() : null)
            ?? ($fromDrawer && ($method !== PaymentMethod::Cash || $branch === null) ? ExpenseRefused::drawerNeedsCashAtABranch() : null);

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(fn (): self => self::store($by, null, $category, $amount, $paidOn, $method, $branch?->getKey(), $payee, $reference, $note, $paidOn->lessThan($today), $fromDrawer));
    }

    /**
     * Record one month of a repeating expense, on its day: nobody recorded
     * it by hand, so no staff member is named (ADR 0047).
     */
    public static function recordRepeating(RepeatingExpense $repeating, CarbonImmutable $paidOn): self
    {
        return self::store(null, $repeating, $repeating->category, $repeating->amount, $paidOn, $repeating->method, $repeating->branch_id, $repeating->payee, null, $repeating->note, false);
    }

    /**
     * Record money of staff pay (ADR 0080), for the whole gym and naming
     * nobody: managers see their branches' expenses, never what someone is
     * paid. Staff pay calls it in its own transaction and writes the money
     * log itself; only it voids the expense again.
     *
     * @throws ExpenseRefused when the amount isn't above zero
     */
    public static function recordStaffPay(Staff $by, StaffPayExpense $for, CarbonImmutable $month, Money $amount, CarbonImmutable $paidOn, PaymentMethod $method, ?string $reference): self
    {
        if (! $amount->isPositive()) {
            throw ExpenseRefused::nothingSpent();
        }

        $expense = new self;
        $expense->forceFill([
            'organization_id' => $by->organization_id,
            'expense_category_id' => ExpenseCategory::defaultOf($by->organization_id, $for->category())->getKey(),
            'amount' => $amount,
            'paid_on' => $paidOn,
            'method' => $method,
            'reference' => self::tidy($reference),
            'staff_pay_kind' => $for,
            'staff_pay_month' => $month->startOfMonth(),
            'recorded_by_staff_id' => $by->getKey(),
        ])->save();

        return $expense;
    }

    /**
     * Why the staff member can't record this, or null when they can.
     */
    public static function refusalToRecord(Staff $by, ExpenseCategory $category, Money $amount, PaymentMethod $method, ?Branch $branch): ?ExpenseRefused
    {
        return match (true) {
            ! $amount->isPositive() => ExpenseRefused::nothingSpent(),
            $category->trashed() => ExpenseRefused::categoryArchived(),
            ! in_array($method, PaymentMethod::forTheDesk(), true) => ExpenseRefused::methodNotForExpenses(),
            $branch === null && ! in_array($by->role, self::ROLES_FOR_THE_WHOLE_GYM, true) => ExpenseRefused::wholeGymNotTheirs(),
            $branch !== null && ! $by->worksAt($branch) => ExpenseRefused::notTheirBranch(),
            default => null,
        };
    }

    /**
     * Save the expense and its money log record, in the caller's transaction.
     */
    private static function store(?Staff $by, ?RepeatingExpense $repeating, ExpenseCategory $category, Money $amount, CarbonImmutable $paidOn, PaymentMethod $method, ?int $branchId, ?string $payee, ?string $reference, ?string $note, bool $backdated, bool $fromDrawer = false): self
    {
        $expense = new self;
        $expense->forceFill([
            'organization_id' => $category->organization_id,
            'branch_id' => $branchId,
            'expense_category_id' => $category->getKey(),
            'amount' => $amount,
            'paid_on' => $paidOn,
            'method' => $method,
            'from_drawer' => $fromDrawer,
            'payee' => self::tidy($payee),
            'reference' => self::tidy($reference),
            'note' => self::tidy($note),
            'recorded_by_staff_id' => $by?->getKey(),
            'repeating_expense_id' => $repeating?->getKey(),
        ])->save();

        Activity::record(ActivityAction::ExpenseRecorded, $expense, $by, $branchId, [
            'category' => $category->displayName(),
            'amount' => $amount,
            'method' => $method->value,
            'payee' => $expense->payee,
            'paid_on' => $paidOn,
            'backdated' => $backdated,
            'repeating' => $repeating !== null,
            'from_drawer' => $fromDrawer,
        ], flagged: $backdated);

        return $expense;
    }

    /**
     * Void the expense, because it was recorded by mistake: it stays listed,
     * with who voided it and why, but no longer counts.
     *
     * @throws ExpenseRefused when it is already voided or no reason is given
     */
    public function void(Staff $by, string $reason): void
    {
        if (trim($reason) === '') {
            throw ExpenseRefused::noReason();
        }

        DB::transaction(function () use ($by, $reason): void {
            $expense = self::query()->lockForUpdate()->findOrFail($this->getKey());

            if ($expense->voided_at !== null) {
                throw ExpenseRefused::alreadyVoided();
            }

            if ($expense->staff_pay_kind !== null) {
                throw ExpenseRefused::undoneInStaffPay();
            }

            if ($by->role === StaffRole::Receptionist && $expense->cash_count_id !== null) {
                throw ExpenseRefused::alreadyCounted();
            }

            $this->markVoided($by, $reason);

            Activity::record(ActivityAction::ExpenseVoided, $this, $by, $this->branch_id, [
                'category' => $this->category()->withTrashed()->first()?->displayName(),
                'amount' => $this->amount,
                'reason' => trim($reason),
            ]);
        });
    }

    /**
     * Void an expense of staff pay, when the payment it was for is undone
     * there; staff pay writes the money log.
     */
    public function voidStaffPay(Staff $by, string $reason): void
    {
        if ($this->staff_pay_kind === null) {
            throw new LogicException('Only an expense of staff pay is voided by staff pay.');
        }

        $this->markVoided($by, $reason);
    }

    /**
     * What of staff pay it was for, such as "Staff pay for Dec 2026", in the
     * reader's language, or null when it was for something else.
     */
    public function staffPayText(): ?string
    {
        return $this->staff_pay_kind === null || $this->staff_pay_month === null
            ? null
            : __(':what for :month', ['what' => __($this->staff_pay_kind->label()), 'month' => ReadableDate::month($this->staff_pay_month, app()->getLocale())]);
    }

    private function markVoided(Staff $by, string $reason): void
    {
        $this->forceFill(['voided_at' => CarbonImmutable::now(), 'voided_by_staff_id' => $by->getKey(), 'void_reason' => trim($reason)])->save();
    }

    /**
     * What was spent, and by category, for the expenses the query finds,
     * voided ones left out.
     *
     * @param  Builder<self>  $expenses
     * @return array{spent: Money, count: int, by_category: array<int, Money>}
     */
    public static function totalsOf(Builder $expenses): array
    {
        $rows = (clone $expenses)->counted()
            ->reorder()
            ->groupBy('expense_category_id')
            ->selectRaw('expense_category_id, SUM(amount_minor) AS spent, COUNT(*) AS expenses')
            ->toBase()
            ->get();
        $byCategory = [];
        $spent = 0;
        $count = 0;

        foreach ($rows as $row) {
            $byCategory[(int) $row->expense_category_id] = Money::ofMinor((int) $row->spent);
            $spent += (int) $row->spent;
            $count += (int) $row->expenses;
        }

        return ['spent' => Money::ofMinor($spent), 'count' => $count, 'by_category' => $byCategory];
    }

    /**
     * Expenses that count: not voided.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function counted(Builder $query): void
    {
        $query->whereNull('voided_at');
    }

    /**
     * Expenses at the branches (every branch when null), and the whole gym's
     * too when asked, for figures such as profit.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function atBranches(Builder $query, ?array $branchIds, bool $andTheWholeGym): void
    {
        $query->where(function (Builder $query) use ($branchIds, $andTheWholeGym): void {
            if ($branchIds === null) {
                $query->whereNotNull('branch_id');
            } else {
                $query->whereIn('branch_id', $branchIds);
            }

            if ($andTheWholeGym) {
                $query->orWhereNull('branch_id');
            }
        });
    }

    /**
     * Whether figures for these branches take in the whole gym's expenses:
     * only for owners and accountants, and only when they look at all their
     * branches rather than choosing one (a branch's profit leaves out what
     * the whole gym spent).
     *
     * @param  list<int>|null  $branchIds
     */
    public static function figuresTakeInTheWholeGym(Staff $staff, ?array $branchIds): bool
    {
        return in_array($staff->role, self::ROLES_FOR_THE_WHOLE_GYM, true) && $branchIds === $staff->limitedToBranchIds();
    }

    /**
     * The expenses a staff member sees: their branches', and the whole gym's
     * for owners and accountants (ADR 0047).
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        if ($staff->role === StaffRole::Receptionist) {
            $query->where('recorded_by_staff_id', $staff->getKey())->where('from_drawer', true);

            return;
        }

        $branchIds = $staff->limitedToBranchIds();
        $seesTheWholeGym = in_array($staff->role, self::ROLES_FOR_THE_WHOLE_GYM, true);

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

    /** @return BelongsTo<Staff, $this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'recorded_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'voided_by_staff_id')->withTrashed();
    }

    private static function tidy(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : trim($text);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_drawer' => 'boolean',
            'branch_id' => 'integer',
            'expense_category_id' => 'integer',
            'amount' => AsMoney::class.':amount_minor,currency',
            'paid_on' => 'immutable_date',
            'method' => PaymentMethod::class,
            'recorded_by_staff_id' => 'integer',
            'repeating_expense_id' => 'integer',
            'voided_at' => 'immutable_datetime',
            'staff_pay_kind' => StaffPayExpense::class,
            'staff_pay_month' => 'immutable_date',
        ];
    }
}

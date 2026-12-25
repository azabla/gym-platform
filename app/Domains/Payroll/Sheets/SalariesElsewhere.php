<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Sheets;

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Salaries a gym recorded as ordinary expenses in a month (ADR 0080), as it
 * did before staff pay, so nobody is paid twice without a warning.
 */
final class SalariesElsewhere
{
    /**
     * How many repeating expenses still record salaries by themselves in the
     * month.
     */
    public static function repeatingIn(CarbonImmutable $month): int
    {
        return RepeatingExpense::query()
            ->running()
            ->whereIn('expense_category_id', self::categoryIds())
            ->where('starts_on', '<=', $month->endOfMonth()->toDateString())
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $month->startOfMonth()->toDateString()))
            ->count();
    }

    /**
     * What salary expenses paid in the month name each person, by staff id.
     *
     * @param  Collection<int, Staff>  $people
     * @return array<int, Money>
     */
    public static function naming(Collection $people, CarbonImmutable $month): array
    {
        $paidTo = Expense::query()
            ->counted()
            ->whereNull('staff_pay_kind')
            ->whereIn('expense_category_id', self::categoryIds())
            ->whereBetween('paid_on', [$month->startOfMonth()->toDateString(), $month->endOfMonth()->toDateString()])
            ->whereNotNull('payee')
            ->selectRaw('LOWER(TRIM(payee)) AS name, SUM(amount_minor) AS paid_minor')
            ->groupByRaw('1')
            ->toBase()
            ->pluck('paid_minor', 'name');
        $named = [];

        foreach ($people as $person) {
            $paid = (int) ($paidTo[mb_strtolower(trim((string) $person->user->name))] ?? 0);

            if ($paid > 0) {
                $named[$person->id] = Money::ofMinor($paid);
            }
        }

        return $named;
    }

    /**
     * @return list<int>
     */
    private static function categoryIds(): array
    {
        return array_values(array_map(intval(...), ExpenseCategory::query()->withTrashed()->where('default_key', DefaultExpenseCategory::Salaries)->pluck('id')->all()));
    }
}

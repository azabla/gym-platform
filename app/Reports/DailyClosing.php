<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Models\CashCount;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * One branch's day, for closing up (ADR 0050): money taken by method,
 * refunds and voids, expenses paid and net cash, the cash counts closed,
 * check-ins let in and turned away, new members, and memberships and
 * training sold (ADR 0052). The
 * printable page, its CSV and the staff API all read it.
 */
final readonly class DailyClosing
{
    public function __construct(
        public Organization $gym,
        public Branch $branch,
        public CarbonImmutable $day,
    ) {}

    /**
     * @return array{
     *     taken: array{received: Money, refunded: Money, net: Money, by_method: array<string, Money>},
     *     voided: array{count: int, amount: Money},
     *     expenses: Money,
     *     cash_in_hand: Money,
     *     cash_counts: list<array{staff: string, expected: Money, counted: Money, difference: Money, checked: bool}>,
     *     check_ins: array{allowed: int, denied: int},
     *     new_members: int,
     *     memberships_sold: int,
     *     training_sold: int,
     *     training_taken: Money,
     *     class_passes_sold: int,
     *     class_passes_taken: Money,
     *     invoices_raised: int,
     *     invoices_taken: Money,
     *     shop_sales: int,
     *     shop_taken: Money
     * }
     */
    public function figures(): array
    {
        $day = $this->day->toDateString();
        $payments = Payment::query()->where('paid_on', $day)->where('branch_id', $this->branch->getKey());
        $taken = Payment::totalsOf($payments);
        $voided = (clone $payments)->whereNotNull('voided_at');
        $expenses = Expense::totalsOf(Expense::query()->where('paid_on', $day)->where('branch_id', $this->branch->getKey()))['spent'];
        $cashTaken = $taken['by_method']['cash'] ?? Money::zero();

        return [
            'taken' => [
                'received' => $taken['received'],
                'refunded' => $taken['refunded'],
                'net' => $taken['net'],
                'by_method' => $taken['by_method'],
            ],
            'voided' => ['count' => $voided->count(), 'amount' => Money::ofMinor((int) $voided->sum('amount_minor'))],
            'expenses' => $expenses,
            'cash_in_hand' => $cashTaken,
            'cash_counts' => array_values(CashCount::query()
                ->where('branch_id', $this->branch->getKey())
                ->where('closed_at', '>=', $this->startOf($this->day))
                ->where('closed_at', '<', $this->startOf($this->day->addDay()))
                ->with('staff.user')
                ->orderBy('closed_at')
                ->get()
                ->map(fn (CashCount $count): array => [
                    'staff' => (string) $count->staff->user?->name,
                    'expected' => $count->expected,
                    'counted' => $count->counted,
                    'difference' => $count->difference(),
                    'checked' => $count->checked_at !== null,
                ])
                ->all()),
            'check_ins' => [
                'allowed' => $this->checkIns()->where('result', CheckInResult::Allowed)->count(),
                'denied' => $this->checkIns()->where('result', CheckInResult::Denied)->count(),
            ],
            'new_members' => Member::query()
                ->where('home_branch_id', $this->branch->getKey())
                ->where('created_at', '>=', $this->startOf($this->day))
                ->where('created_at', '<', $this->startOf($this->day->addDay()))
                ->count(),
            'memberships_sold' => Membership::query()
                ->ofMembersAtAnyOf([(int) $this->branch->getKey()])
                ->where('created_at', '>=', $this->startOf($this->day))
                ->where('created_at', '<', $this->startOf($this->day->addDay()))
                ->count(),
            // Personal training sold at the branch, and of the net, what was taken for it (ADR 0052).
            'training_sold' => TrainingPack::query()
                ->where('branch_id', $this->branch->getKey())
                ->where('created_at', '>=', $this->startOf($this->day))
                ->where('created_at', '<', $this->startOf($this->day->addDay()))
                ->count(),
            'training_taken' => Payment::totalsOf((clone $payments)->whereNotNull('training_pack_id'))['net'],
            // Class passes sold at the branch, and what was taken for them (ADR 0057).
            'class_passes_sold' => ClassPass::query()
                ->where('branch_id', $this->branch->getKey())
                ->where('created_at', '>=', $this->startOf($this->day))
                ->where('created_at', '<', $this->startOf($this->day->addDay()))
                ->count(),
            'class_passes_taken' => Payment::totalsOf((clone $payments)->whereNotNull('class_pass_id'))['net'],
            // Invoices raised at the branch that day, and what was taken on invoices (ADR 0071).
            'invoices_raised' => Invoice::query()->where('branch_id', $this->branch->getKey())->where('issued_on', $day)->count(),
            'invoices_taken' => Payment::totalsOf((clone $payments)->whereNotNull('invoice_id'))['net'],
            // Desk shop sales at the branch that day, not voided, and what was taken for them (ADR 0073).
            'shop_sales' => ShopSale::query()->where('branch_id', $this->branch->getKey())->where('sold_on', $day)->whereNull('voided_at')->count(),
            'shop_taken' => Payment::totalsOf((clone $payments)->whereNotNull('shop_sale_id'))['net'],
        ];
    }

    /**
     * @return Builder<CheckIn>
     */
    private function checkIns(): Builder
    {
        return CheckIn::query()
            ->where('branch_id', $this->branch->getKey())
            ->where('checked_in_at', '>=', $this->startOf($this->day))
            ->where('checked_in_at', '<', $this->startOf($this->day->addDay()));
    }

    private function startOf(CarbonImmutable $day): CarbonImmutable
    {
        return CarbonImmutable::parse($day->toDateString(), $this->gym->timezone)->utc();
    }
}

<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Models\Payment;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Currency;
use App\Domains\Shared\Money\Money;

/**
 * What each staff member took in the period at the branches, by method
 * (ADR 0050): payments taken, refunds given and voids, and the net, which
 * is what they should be able to account for. Brought-in money isn't money
 * taken (ADR 0044), and online payments have no staff member.
 */
final class TakingsByStaffReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'takings-by-staff';
    }

    public function headings(): array
    {
        return ['Staff', 'Method', 'Payments', 'Taken', 'Refunded', 'Voided', 'Net', 'Currency'];
    }

    public function rows(): iterable
    {
        $rows = Payment::query()
            ->where('paid_on', '>=', $this->period->from->toDateString())
            ->where('paid_on', '<=', $this->period->to->toDateString())
            ->takenAtAnyOf($this->period->branchIds)
            ->whereNotIn('method', PaymentMethod::notMoneyTaken())
            ->whereNotNull('received_by_staff_id')
            ->groupBy('received_by_staff_id', 'method', 'currency')
            ->selectRaw('received_by_staff_id, method, currency')
            ->selectRaw('COUNT(*) FILTER (WHERE type = ? AND voided_at IS NULL) AS payments', [PaymentType::Payment->value])
            ->selectRaw('COALESCE(SUM(amount_minor) FILTER (WHERE type = ? AND voided_at IS NULL), 0) AS taken', [PaymentType::Payment->value])
            ->selectRaw('COALESCE(SUM(amount_minor) FILTER (WHERE type = ? AND voided_at IS NULL), 0) AS refunded', [PaymentType::Refund->value])
            ->selectRaw('COALESCE(SUM(amount_minor) FILTER (WHERE voided_at IS NOT NULL), 0) AS voided')
            ->toBase()
            ->get();

        $names = Staff::query()->withTrashed()->with('user')->whereKey($rows->pluck('received_by_staff_id')->all())->get()
            ->mapWithKeys(fn (Staff $staff): array => [(int) $staff->id => (string) $staff->user?->name]);

        foreach ($rows->sortBy(fn (object $row): string => ($names[(int) $row->received_by_staff_id] ?? '').' '.$row->method) as $row) {
            $currency = Currency::from((string) $row->currency);
            $taken = Money::ofMinor((int) $row->taken, $currency);
            $refunded = Money::ofMinor((int) $row->refunded, $currency);

            yield [
                $names[(int) $row->received_by_staff_id] ?? '',
                PaymentMethod::from((string) $row->method)->label(),
                (string) $row->payments,
                $taken->toDecimal(),
                $refunded->toDecimal(),
                Money::ofMinor((int) $row->voided, $currency)->toDecimal(),
                $taken->subtract($refunded)->toDecimal(),
                $currency->value,
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->period->gym;
    }

    protected function describeDays(): string
    {
        return $this->period->describe();
    }
}

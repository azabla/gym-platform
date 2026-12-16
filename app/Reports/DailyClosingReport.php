<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;

/**
 * One branch's day as a CSV file, one figure a row (ADR 0050).
 */
final class DailyClosingReport extends Report
{
    public function __construct(private readonly DailyClosing $closing) {}

    public function name(): string
    {
        return 'daily-closing-'.str($this->closing->branch->name)->slug()->toString();
    }

    public function headings(): array
    {
        return ['Section', 'Item', 'Value'];
    }

    public function rows(): iterable
    {
        $figures = $this->closing->figures();
        $money = fn (Money $amount): string => $amount->toDecimal();

        yield ['Day', $this->closing->branch->name, $this->closing->day->toDateString()];

        foreach ($figures['taken']['by_method'] as $method => $net) {
            yield ['Taken', PaymentMethod::from($method)->label(), $money($net)];
        }

        yield ['Taken', 'Received', $money($figures['taken']['received'])];
        yield ['Taken', 'Refunded', $money($figures['taken']['refunded'])];
        yield ['Taken', 'Net', $money($figures['taken']['net'])];
        yield ['Voided', 'Payments voided', (string) $figures['voided']['count']];
        yield ['Voided', 'Amount voided', $money($figures['voided']['amount'])];
        yield ['Expenses', 'Paid at the branch', $money($figures['expenses'])];
        yield ['Cash', 'Cash taken, net', $money($figures['cash_in_hand'])];

        foreach ($figures['cash_counts'] as $count) {
            yield ['Cash count', $count['staff'], 'expected '.$money($count['expected']).', counted '.$money($count['counted']).', difference '.$money($count['difference']).($count['checked'] ? ', checked' : '')];
        }

        yield ['Check-ins', 'Let in', (string) $figures['check_ins']['allowed']];
        yield ['Check-ins', 'Turned away', (string) $figures['check_ins']['denied']];
        yield ['Members', 'New members', (string) $figures['new_members']];
        yield ['Members', 'Memberships sold', (string) $figures['memberships_sold']];
        yield ['Members', 'Training sold', (string) $figures['training_sold']];
        yield ['Taken', 'Of it for training', $money($figures['training_taken'])];
        yield ['Members', 'Class passes sold', (string) $figures['class_passes_sold']];
        yield ['Taken', 'Of it for class passes', $money($figures['class_passes_taken'])];
        yield ['Members', 'Invoices raised', (string) $figures['invoices_raised']];
        yield ['Taken', 'Of it on invoices', $money($figures['invoices_taken'])];
        yield ['Members', 'Shop sales', (string) $figures['shop_sales']];
        yield ['Taken', 'Of it at the shop', $money($figures['shop_taken'])];
    }

    protected function gym(): Organization
    {
        return $this->closing->gym;
    }

    protected function describeDays(): string
    {
        return $this->closing->day->toDateString();
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Sheets;

use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Shared\Money\Money;

/**
 * One line of someone's pay that counts (ADR 0080): below zero when it is
 * taken off. The details are the figures it comes from, such as minutes, for
 * the payslip to put in words.
 */
final readonly class SheetLine
{
    /**
     * @param  array<string, int|string>  $details
     */
    public function __construct(
        public PayLineKind $kind,
        public Money $amount,
        public array $details = [],
        public bool $isTaxed = true,
        public ?string $note = null,
        public ?int $id = null,
    ) {}

    /**
     * How much of it income tax is on: all or none, but for an allowance with
     * a part that isn't taxed (ADR 0086).
     */
    public function taxed(): Money
    {
        return $this->isTaxed ? $this->amount->subtract(Money::ofMinor((int) ($this->details['untaxed_minor'] ?? 0))) : Money::zero();
    }
}

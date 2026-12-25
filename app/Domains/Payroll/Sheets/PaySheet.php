<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Sheets;

use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What one person's pay for a month comes to (ADR 0080): worked out as the
 * month goes until it is approved, and as it was fixed from then on.
 */
final readonly class PaySheet
{
    /** Taking off more than this part of the pay needs the person's written word. */
    public const MOST_TAKEN_OFF = 3;

    /**
     * @param  list<SheetLine>  $lines  what counts, in a payslip's order
     * @param  list<Suggestion>  $suggestions  none once approved
     */
    public function __construct(
        public int $staffId,
        public CarbonImmutable $month,
        public MonthPayStatus $status,
        public PayBasis $basis,
        public ?Money $rate,
        public MonthFacts $facts,
        public array $lines,
        public array $suggestions = [],
        public ?int $id = null,
    ) {}

    /**
     * Everything added up before anything is taken off.
     */
    public function earned(): Money
    {
        return $this->sumOf(fn (SheetLine $line): bool => $line->amount->isPositive());
    }

    /**
     * What is taken off, as an amount above zero.
     */
    public function takenOff(): Money
    {
        return $this->sumOf(fn (SheetLine $line): bool => $line->amount->isNegative())->negate();
    }

    /**
     * What the person is paid.
     */
    public function net(): Money
    {
        return $this->sumOf(fn (SheetLine $line): bool => true);
    }

    /**
     * Whether more than a third of the pay is taken off.
     */
    public function takesOffMoreThanAThird(): bool
    {
        return $this->takenOff()->multiply(self::MOST_TAKEN_OFF)->isGreaterThan($this->earned());
    }

    /**
     * @return list<Suggestion>
     */
    public function undecided(): array
    {
        return array_values(array_filter($this->suggestions, fn (Suggestion $suggestion): bool => $suggestion->isUndecided()));
    }

    public function suggestionOf(PayLineKind $kind): ?Suggestion
    {
        return array_find($this->suggestions, fn (Suggestion $suggestion): bool => $suggestion->kind === $kind);
    }

    /**
     * @param  callable(SheetLine): bool  $counts
     */
    private function sumOf(callable $counts): Money
    {
        return array_reduce(
            array_filter($this->lines, $counts),
            fn (Money $sum, SheetLine $line): Money => $sum->add($line->amount),
            Money::zero(),
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Enums;

/**
 * What a line of someone's pay is for (ADR 0080), in the order a payslip
 * lists them. Some are counted by themselves, some only suggested until a
 * person accepts or changes them, and some typed by hand.
 */
enum PayLineKind: string
{
    case Salary = 'salary';
    case Hours = 'hours';
    case Sessions = 'sessions';
    case ExtraHours = 'extra_hours';
    // What changed in the month before after it was approved; may go either way.
    case Carried = 'carried';
    case Addition = 'addition';
    case Missed = 'missed';
    case Late = 'late';
    case Unpaid = 'unpaid';
    case Deduction = 'deduction';
    case Advance = 'advance';
    case IncomeTax = 'income_tax';
    case Pension = 'pension';

    public function label(): string
    {
        return match ($this) {
            self::Salary => 'Salary',
            self::Hours => 'Hours worked',
            self::Sessions => 'Training sessions',
            self::ExtraHours => 'Extra hours',
            self::Carried => 'Changes to the month before',
            self::Addition => 'Addition',
            self::Missed => 'Missed shifts',
            self::Late => 'Late or gone early',
            self::Unpaid => 'Unpaid leave',
            self::Deduction => 'Deduction',
            self::Advance => 'Advance taken back',
            self::IncomeTax => 'Income tax',
            self::Pension => 'Pension',
        };
    }

    /**
     * Whether it only counts once a person accepts or changes it.
     */
    public function isSuggested(): bool
    {
        return in_array($this, self::suggested(), true);
    }

    /**
     * Whether staff type it, with a reason; there may be several.
     */
    public function isTyped(): bool
    {
        return $this === self::Addition || $this === self::Deduction;
    }

    /**
     * Whether the law takes it, rather than the gym.
     */
    public function isStatutory(): bool
    {
        return $this === self::IncomeTax || $this === self::Pension;
    }

    /**
     * @return list<self>
     */
    public static function suggested(): array
    {
        return [self::ExtraHours, self::Carried, self::Missed, self::Late, self::Unpaid, self::Advance];
    }
}

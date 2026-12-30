<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Enums;

/**
 * What time off is for (ADR 0085). Annual days come out of what each person
 * has for the year; the others are only counted. The person, owners and the
 * managers who manage them see it, as it can be about their health.
 */
enum LeaveKind: string
{
    case Annual = 'annual';
    case Sick = 'sick';
    case Unpaid = 'unpaid';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Annual => 'Annual leave',
            self::Sick => 'Sick leave',
            self::Unpaid => 'Unpaid leave',
            self::Other => 'Other',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Enums;

/**
 * How an owner's request for another platform plan ended (ADR 0081).
 */
enum PlanRequestOutcome: string
{
    case Accepted = 'accepted';
    case Declined = 'declined';
    /** An owner took it back. */
    case Withdrawn = 'withdrawn';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}

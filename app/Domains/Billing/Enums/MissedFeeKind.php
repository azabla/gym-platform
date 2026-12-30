<?php

declare(strict_types=1);

namespace App\Domains\Billing\Enums;

/**
 * What a member pays a fee for (ADR 0087).
 */
enum MissedFeeKind: string
{
    case LateCancel = 'late_cancel';
    case NoShow = 'no_show';
}

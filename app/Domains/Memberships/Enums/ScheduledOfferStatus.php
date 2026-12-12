<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Enums;

/**
 * Where an offer scheduled for later stands: waiting for its time, given,
 * or cancelled before it went. See ADR 0064.
 */
enum ScheduledOfferStatus: string
{
    case Scheduled = 'scheduled';
    case Given = 'given';
    case Cancelled = 'cancelled';
}

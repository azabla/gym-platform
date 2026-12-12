<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Enums;

/**
 * Where an offer scheduled for later stands: waiting for its time, given,
 * cancelled before it went (ADR 0064), or not given because its audience
 * had grown past 500 members (ADR 0065).
 */
enum ScheduledOfferStatus: string
{
    case Scheduled = 'scheduled';
    case Given = 'given';
    case Cancelled = 'cancelled';
    case NotGiven = 'not_given';
}

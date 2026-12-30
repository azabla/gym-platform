<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Enums;

/**
 * Where time off someone asked for stands (ADR 0085).
 */
enum RequestStatus: string
{
    case Waiting = 'waiting';
    case Approved = 'approved';
    case Refused = 'refused';
    case Withdrawn = 'withdrawn';
}

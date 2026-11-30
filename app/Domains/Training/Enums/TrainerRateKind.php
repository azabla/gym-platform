<?php

declare(strict_types=1);

namespace App\Domains\Training\Enums;

/**
 * How a trainer is paid for a session (ADR 0052).
 */
enum TrainerRateKind: string
{
    /** A percentage of the session's share of the training's price. */
    case Percent = 'percent';

    /** A fixed amount for each session. */
    case PerSession = 'per_session';
}

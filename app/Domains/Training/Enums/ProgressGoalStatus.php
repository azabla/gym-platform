<?php

declare(strict_types=1);

namespace App\Domains\Training\Enums;

/**
 * Where a member's goal stands (ADR 0074): under way, reached by a
 * measurement, missed (its day passed first, though a later measurement can
 * still reach it) or stopped.
 */
enum ProgressGoalStatus: string
{
    case Active = 'active';
    case Reached = 'reached';
    case Missed = 'missed';
    case Stopped = 'stopped';

    public function label(): string
    {
        return ucfirst($this->value);
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Enums;

/**
 * Where a shift stands (ADR 0079), worked out from the clock-ins and never
 * stored.
 */
enum ShiftState: string
{
    /** Taken off the rota: they aren't expected. */
    case Off = 'off';

    /** It hasn't started, or only just, and they aren't in. */
    case ToCome = 'to_come';

    /** It is going on, and they still haven't come. */
    case Late = 'late';

    /** They are in. */
    case In = 'in';

    /** They came and went again, and it is still going on. */
    case Out = 'out';

    /** It is over, and they came. */
    case Worked = 'worked';

    /** It is over, and they never came. */
    case Missed = 'missed';

    /** They didn't clock in, but no screen at the branch showed a code. */
    case NotChecked = 'not_checked';
}

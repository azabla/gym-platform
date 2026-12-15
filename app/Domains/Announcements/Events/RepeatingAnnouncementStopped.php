<?php

declare(strict_types=1);

namespace App\Domains\Announcements\Events;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A repeating announcement stopped by itself, its audience archived (ADR 0066).
 */
final class RepeatingAnnouncementStopped implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly RepeatingAnnouncement $repeatingAnnouncement) {}
}

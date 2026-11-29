<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Notifications\DatabaseNotification;

/**
 * A message in a member's or staff member's inbox, as Laravel keeps it,
 * cleared 90 days after it was sent by the nightly prune (ADR 0049): old
 * messages name people and amounts nobody needs to keep.
 */
class InboxMessage extends DatabaseNotification
{
    use MassPrunable;

    /** How long a message stays in the inbox. */
    public const KEPT_FOR_DAYS = 90;

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', CarbonImmutable::now()->subDays(self::KEPT_FOR_DAYS));
    }
}

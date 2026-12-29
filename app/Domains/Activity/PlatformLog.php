<?php

declare(strict_types=1);

namespace App\Domains\Activity;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\Models\PlatformActivity;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * Keeps the log of what platform admins did (ADR 0083), as Activity keeps a
 * gym's money log. Each action calls it inside its own transaction, so
 * nothing lands without its line and nothing refused leaves one. It never
 * names a gym's members.
 */
final class PlatformLog
{
    /**
     * @param  User|null  $by  null when it is done with a command on the server
     * @param  array<string, scalar|Money|CarbonImmutable|null>  $details  what to show: amounts, dates, reasons, before and after
     */
    public static function record(PlatformAction $action, ?User $by, ?Organization $gym = null, array $details = []): PlatformActivity
    {
        $line = new PlatformActivity;
        $line->forceFill([
            'user_id' => $by?->getKey(),
            'organization_id' => $gym?->getKey(),
            'action' => $action,
            'details' => array_map(Activity::stored(...), $details),
            'occurred_at' => CarbonImmutable::now(),
        ])->save();

        return $line;
    }

    /**
     * Only what differs, as "price" and "price_was".
     *
     * @param  array<string, scalar|Money|CarbonImmutable|null>  $before
     * @param  array<string, scalar|Money|CarbonImmutable|null>  $after
     * @return array<string, scalar|null>
     */
    public static function changes(array $before, array $after): array
    {
        $changes = [];

        foreach ($after as $key => $value) {
            $now = Activity::stored($value);
            $was = Activity::stored($before[$key] ?? null);

            if ($now !== $was) {
                $changes[$key] = $now;
                $changes[$key.'_was'] = $was;
            }
        }

        return $changes;
    }
}

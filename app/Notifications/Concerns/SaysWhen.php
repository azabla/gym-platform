<?php

namespace App\Notifications\Concerns;

use App\Domains\Organizations\Models\Organization;

/**
 * The day in a reminder: "today" where the gym is, or the date, since a gym
 * may remind its members up to two days before (ADR 0082).
 */
trait SaysWhen
{
    /**
     * @return array{translate: string, with?: array{session_on: string}}
     */
    private static function when(int $organizationId, string $day): array
    {
        return Organization::query()->findOrFail($organizationId)->today()->toDateString() === $day
            ? ['translate' => 'notifications.when.today']
            : ['translate' => 'notifications.when.on_day', 'with' => ['session_on' => $day]];
    }
}

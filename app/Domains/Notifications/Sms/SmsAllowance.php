<?php

declare(strict_types=1);

namespace App\Domains\Notifications\Sms;

/**
 * Whose count a text is on, and whether they have room for it (ADR 0084).
 * The app tells, as this domain knows no gyms.
 */
interface SmsAllowance
{
    /**
     * Count a text of so many SMS before it goes, or say that it is held.
     */
    public function take(object $notifiable, SendableBySms $notification, int $parts): bool;

    /**
     * Take back a text that was counted and didn't go.
     */
    public function giveBack(object $notifiable, SendableBySms $notification, int $parts): void;
}

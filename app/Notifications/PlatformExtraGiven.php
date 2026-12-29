<?php

namespace App\Notifications;

use App\Domains\PlatformBilling\Models\GymExtra;

/**
 * The platform gave the gym something on top of its plan (ADR 0083): what it
 * is, until when and for how much.
 */
final class PlatformExtraGiven extends GymBillNotification
{
    public static function for(GymExtra $extra): self
    {
        $parts = [
            $extra->ends_on === null
                ? ['translate' => 'staff_notifications.extra_parts.no_end']
                : ['translate' => 'staff_notifications.extra_parts.until', 'with' => ['ends_on' => $extra->ends_on->toDateString()]],
            $extra->isFree()
                ? ['translate' => 'staff_notifications.extra_parts.free']
                : ['translate' => 'staff_notifications.extra_parts.price', 'with' => ['amount' => $extra->monthly_price->format()]],
        ];

        return new self(
            details: ['extra' => self::named($extra), 'terms' => ['each' => $parts, 'between' => ' ']],
            data: ['gym_extra_id' => (string) $extra->getKey()],
        );
    }

    /**
     * What it is, written in the reader's language.
     *
     * @return array<string, mixed>
     */
    public static function named(GymExtra $extra): array
    {
        return $extra->limit === null
            ? ['translate' => (string) $extra->feature?->label()]
            : ['translate' => ':what: :count more', 'with' => ['what' => ['translate' => $extra->limit->shortLabel()], 'count' => (int) $extra->how_many]];
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_extra_given';
    }
}

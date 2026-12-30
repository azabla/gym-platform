<?php

namespace App\Notifications;

use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\ShiftSwap;
use Carbon\CarbonImmutable;

/**
 * A swap of shifts was asked for or moved on (ADR 0085), for whoever it
 * waits for next or whom it concerns. It opens the requests.
 */
final class ShiftSwapNews extends StaffNotification
{
    use NeverByText;

    /**
     * @param  string  $type  the text it uses, in lang/en/staff_notifications.php
     */
    public static function for(ShiftSwap $swap, string $type): self
    {
        $timezone = Organization::query()->findOrFail($swap->organization_id)->timezone;

        return new self(
            details: [
                'type' => $type,
                'name' => self::nameOf($swap->staff),
                'colleague' => self::nameOf($swap->colleague),
                'by' => self::nameOf($swap->answeredBy),
                'shift' => self::shift($swap->starts_at, $swap->ends_at, (string) $swap->branch?->name, $timezone),
                ...($swap->back_starts_at === null || $swap->back_ends_at === null ? [] : [
                    'back' => self::shift($swap->back_starts_at, $swap->back_ends_at, (string) $swap->backBranch?->name, $timezone),
                ]),
            ],
            data: ['shift_swap_id' => (string) $swap->id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return (string) $this->details['type'];
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Shifts;
    }

    /**
     * "Tuesday 8 December, 06:00–14:00 at Bole", in the reader's language.
     *
     * @return array{translate: string, with: array<string, string>}
     */
    private static function shift(CarbonImmutable $startsAt, CarbonImmutable $endsAt, string $branch, string $timezone): array
    {
        return ['translate' => 'staff_notifications.one_shift', 'with' => [
            'starts_on' => $startsAt->setTimezone($timezone)->toDateString(),
            'from' => $startsAt->setTimezone($timezone)->format('H:i'),
            'until' => $endsAt->setTimezone($timezone)->format('H:i'),
            'branch' => $branch,
        ]];
    }

    private static function nameOf(?Staff $staff): string
    {
        return (string) $staff?->user?->name;
    }
}

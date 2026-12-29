<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SmsAllowance;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;

/**
 * Counts the SMS a gym causes, to its members, staff and leads, on the gym
 * (ADR 0084). Sign-in codes, password links and invites go to users, and the
 * platform's own messages to owners are the platform's: none of those count.
 */
final class GymSmsAllowance implements SmsAllowance
{
    public function take(object $notifiable, SendableBySms $notification, int $parts): bool
    {
        $gym = self::gymOf($notifiable, $notification);

        // A text that can't be counted still goes.
        return $gym === null || rescue(fn (): bool => $this->takeFrom($gym, $parts), true);
    }

    public function giveBack(object $notifiable, SendableBySms $notification, int $parts): void
    {
        $gym = self::gymOf($notifiable, $notification);

        if ($gym !== null) {
            rescue(fn () => GymSmsCounts::giveBack((int) $gym->getKey(), self::monthOf($gym), $parts));
        }
    }

    /**
     * The month where the gym is, as its first day.
     */
    public static function monthOf(Organization $gym): CarbonImmutable
    {
        return $gym->today()->startOfMonth();
    }

    private function takeFrom(Organization $gym, int $parts): bool
    {
        return GymSmsCounts::take((int) $gym->getKey(), self::monthOf($gym), $parts, null);
    }

    private static function gymOf(object $notifiable, SendableBySms $notification): ?Organization
    {
        if ($notification instanceof GymBillNotification || $notification instanceof SupportVisitStarted) {
            return null;
        }

        return $notifiable instanceof Member || $notifiable instanceof Staff || $notifiable instanceof Lead
            ? Organization::query()->find($notifiable->organization_id)
            : null;
    }
}

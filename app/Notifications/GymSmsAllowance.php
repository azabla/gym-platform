<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Notifications\Sms\SendableBySms;
use App\Domains\Notifications\Sms\SentPastTheLimit;
use App\Domains\Notifications\Sms\SmsAllowance;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use Carbon\CarbonImmutable;

/**
 * Counts the SMS a gym causes, to its members, staff and leads, on the gym,
 * and holds those past what its platform plan allows a month (ADR 0084). Sign-in codes, password links and invites go to users, and the
 * platform's own messages to owners are the platform's: none of those count.
 */
final readonly class GymSmsAllowance implements SmsAllowance
{
    /** From how much of its SMS a gym's owners are told that they run out, in percent. */
    public const NEARLY_OUT = 80;

    public function __construct(private Packages $packages) {}

    public function take(object $notifiable, SendableBySms $notification, int $parts): bool
    {
        $gym = self::gymOf($notifiable, $notification);

        // A text that can't be counted still goes.
        return $gym === null || rescue(fn (): bool => $this->takeFrom($gym, $parts, $notification instanceof SentPastTheLimit), true);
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

    /**
     * One that goes past the limit is counted too, so others may be held.
     */
    private function takeFrom(Organization $gym, int $parts, bool $goesAnyway): bool
    {
        $id = (int) $gym->getKey();
        $month = self::monthOf($gym);
        $most = $this->packages->of($gym)->limitOf(Limit::Sms);
        $goes = GymSmsCounts::take($id, $month, $parts, $goesAnyway ? null : $most);

        if (! $goes) {
            GymSmsCounts::held($id, $month, $parts);
        }

        if ($most !== null) {
            rescue(fn () => self::tellOwners($gym, $most));
        }

        return $goes;
    }

    private static function tellOwners(Organization $gym, int $most): void
    {
        $toTell = GymSmsCounts::claimToTell((int) $gym->getKey(), self::monthOf($gym), $most, self::NEARLY_OUT);

        if ($toTell !== null) {
            GymSmsRunningOut::for($gym, $most, areOut: $toTell === 'out')->toOwnersAt($gym);
        }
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

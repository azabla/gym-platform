<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Shifts\Models\ClockInScreen;
use Illuminate\Support\Facades\Cookie;

/**
 * What makes one browser a branch's clock-in screen (ADR 0079): a cookie
 * holding the screen's token, one for each gym, that no script can read. It
 * is kept anew each time the door screen opens, as browsers drop any after
 * 400 days.
 */
final class ClockInCookie
{
    private const MINUTES = 400 * 24 * 60;

    /**
     * The screen this browser is at the gym, if any.
     */
    public static function screen(Organization $gym): ?ClockInScreen
    {
        $token = request()->cookie(self::name($gym));

        return is_string($token) ? ClockInScreen::holding($token) : null;
    }

    public static function keep(Organization $gym, string $token): void
    {
        Cookie::queue(self::name($gym), $token, self::MINUTES);
    }

    public static function keepAnew(Organization $gym): void
    {
        $token = request()->cookie(self::name($gym));

        if (is_string($token) && ClockInScreen::holding($token) !== null) {
            self::keep($gym, $token);
        }
    }

    public static function forget(Organization $gym): void
    {
        Cookie::queue(Cookie::forget(self::name($gym)));
    }

    public static function name(Organization $gym): string
    {
        return "clock_in_screen_{$gym->id}";
    }
}

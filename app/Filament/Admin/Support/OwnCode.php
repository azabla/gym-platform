<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Forms\Components\OneTimeCodeInput;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Asks an admin for a code from their own authenticator app before they
 * change who runs the platform (ADR 0083), so a laptop left open isn't
 * enough. A code works once.
 */
final class OwnCode
{
    /** Wrong codes an admin may try in a minute. */
    private const TRIES = 5;

    public static function field(): OneTimeCodeInput
    {
        return OneTimeCodeInput::make('own_code')
            ->label('Your own code')
            ->helperText('From your authenticator app, to check it is you. If you just used one, wait for the next.')
            ->required();
    }

    /**
     * Checked when everything else is filled in right, as a code is used up
     * by checking it.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException when it is wrong, used already or tried too often
     */
    public static function check(array $data, Action $action): void
    {
        $key = 'admin-own-code:'.AdminAccess::admin()->getKey();

        if (RateLimiter::tooManyAttempts($key, self::TRIES)) {
            self::refuse($action, 'Too many wrong codes. Try again in a minute.');
        }

        if (! AppAuthentication::make()->verifyCode((string) ($data['own_code'] ?? ''), shouldPreventCodeReuse: true)) {
            RateLimiter::hit($key);
            self::refuse($action, 'This code is wrong or was used already.');
        }

        RateLimiter::clear($key);
    }

    private static function refuse(Action $action, string $why): never
    {
        throw ValidationException::withMessages(['mountedActions.'.($action->getNestingIndex() ?? 0).'.data.own_code' => $why]);
    }
}

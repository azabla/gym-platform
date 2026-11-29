<?php

declare(strict_types=1);

namespace App\Filament\Admin;

use App\Domains\Identity\Models\User;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\Table;

/**
 * A user signed in to the admin panel: only platform admins, made by the
 * platform:admins command, may open it. Working at a gym gives no way in
 * (ADR 0042). Each admin signs in with a code from an authenticator app as
 * well as their password, with one-time recovery codes for a lost phone
 * (ADR 0048).
 */
#[Table('users')]
class AdminUser extends User implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery
{
    use InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery;

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_platform_admin === true;
    }

    /**
     * The name the authenticator app shows beside the code: admins sign in
     * with their phone, and may have no email.
     */
    public function getAppAuthenticationHolderName(): string
    {
        return (string) ($this->phone ?? $this->email ?? $this->name);
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

use App\Domains\Identity\Models\User;
use Filament\Facades\Filament;

/**
 * Who is using the admin panel, and whether they are a full admin or one for
 * support (ADR 0083). Anything new in the panel is for full admins unless it
 * says otherwise.
 */
final class AdminAccess
{
    public static function admin(): User
    {
        $admin = Filament::auth()->user();
        abort_unless($admin instanceof User, 403);

        return $admin;
    }

    public static function isFull(): bool
    {
        $admin = Filament::auth()->user();

        return $admin instanceof User && $admin->isFullPlatformAdmin();
    }
}

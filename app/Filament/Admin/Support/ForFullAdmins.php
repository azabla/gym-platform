<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

/**
 * For the admin panel's pages and widgets that only full admins see (ADR
 * 0083). It is checked again on every update, so one open when its admin's
 * kind changes stops there.
 */
trait ForFullAdmins
{
    public static function canAccess(): bool
    {
        return AdminAccess::isFull();
    }

    public static function canView(): bool
    {
        return AdminAccess::isFull();
    }

    public function hydrateForFullAdmins(): void
    {
        abort_unless(AdminAccess::isFull(), 403);
    }
}

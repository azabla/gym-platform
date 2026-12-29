<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Platform;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\PasswordLink;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Exceptions\PlatformAdminRefused;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use Illuminate\Support\Facades\DB;

/**
 * Who runs the platform (ADR 0083): the only way anyone becomes an admin,
 * changes kind or stops being one, from the Admins page or, with nobody as
 * who did it, from the platform:admins command. Nobody changes themselves,
 * so a full admin always remains.
 */
final class PlatformAdmins
{
    /**
     * Make the person with the phone an admin, with a user of their own if
     * they have none yet. An account they have keeps its name and password.
     * One added by an admin is told by SMS; the command shows the link itself.
     *
     * @throws PlatformAdminRefused when they are one already
     */
    public static function add(PhoneNumber $phone, string $name, PlatformRole $role, ?User $by): User
    {
        return DB::transaction(function () use ($phone, $name, $role, $by): User {
            $user = self::locked(User::forPhone($phone, trim($name)));

            if ($user->is_platform_admin) {
                throw PlatformAdminRefused::alreadyAnAdmin($user->name);
            }

            $user->makePlatformAdmin(role: $role);
            PlatformLog::record(PlatformAction::AdminAdded, $by, details: ['name' => $user->name, 'role' => $role->value]);

            if ($by !== null) {
                PasswordLink::inviteAdmin($user);
            }

            return $user;
        });
    }

    /**
     * @throws PlatformAdminRefused when it is themselves or they aren't one any more
     */
    public static function changeRole(User $admin, PlatformRole $role, ?User $by): void
    {
        self::onAnother($admin, $by, function (User $admin) use ($role, $by): void {
            $was = $admin->platform_role;

            if ($was === $role) {
                return;
            }

            $admin->makePlatformAdmin(role: $role);
            PlatformLog::record(PlatformAction::AdminRoleChanged, $by, details: ['name' => $admin->name, 'role' => $role->value, 'role_was' => $was?->value]);
        });
    }

    /**
     * Their account stays, for a gym they may work at; they no longer open
     * the admin panel, and have no authenticator app to come back with.
     *
     * @throws PlatformAdminRefused when it is themselves or they aren't one any more
     */
    public static function remove(User $admin, ?User $by): void
    {
        self::onAnother($admin, $by, function (User $admin) use ($by): void {
            $admin->makePlatformAdmin(false);
            $admin->forgetAuthenticator();
            PlatformLog::record(PlatformAction::AdminRemoved, $by, details: ['name' => $admin->name]);
        });
    }

    /**
     * For a lost phone: they set up a new authenticator app on their next
     * sign-in (ADR 0048).
     *
     * @throws PlatformAdminRefused when it is themselves or they aren't one any more
     */
    public static function resetAuthenticator(User $admin, ?User $by): void
    {
        self::onAnother($admin, $by, function (User $admin) use ($by): void {
            $admin->forgetAuthenticator();
            PlatformLog::record(PlatformAction::AdminAuthenticatorReset, $by, details: ['name' => $admin->name]);
        });
    }

    /**
     * Every admin is locked, in the same order everywhere, so two full admins
     * can't remove each other at the same moment.
     *
     * @param  callable(User): void  $change
     */
    private static function onAnother(User $admin, ?User $by, callable $change): void
    {
        DB::transaction(function () use ($admin, $by, $change): void {
            $admins = User::query()->where('is_platform_admin', true)->orderBy('id')->lockForUpdate()->get();

            if ($by !== null && $by->getKey() === $admin->getKey()) {
                throw PlatformAdminRefused::yourself();
            }

            $now = $admins->find($admin->getKey());
            $doneBy = $by === null ? null : $admins->find($by->getKey());

            if ($now === null || ($by !== null && ($doneBy === null || ! $doneBy->isFullPlatformAdmin()))) {
                throw PlatformAdminRefused::notAnAdmin();
            }

            $change($now);
            $admin->refresh();
        });
    }

    private static function locked(User $user): User
    {
        return User::query()->lockForUpdate()->findOrFail($user->getKey());
    }
}

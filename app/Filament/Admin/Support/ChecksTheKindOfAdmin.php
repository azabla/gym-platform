<?php

declare(strict_types=1);

namespace App\Filament\Admin\Support;

use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * For the admin panel's resources (ADR 0083): full admins do everything, and
 * support admins only what the resource lists in FOR_SUPPORT, such as "view".
 */
trait ChecksTheKindOfAdmin
{
    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $forSupport = defined(static::class.'::FOR_SUPPORT') ? constant(static::class.'::FOR_SUPPORT') : [];

        return AdminAccess::isFull() || in_array($action, $forSupport, true)
            ? Response::allow()
            : Response::deny('Only full admins can do this.');
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Exceptions;

use DomainException;

/**
 * An owner asking for a platform plan the gym can't ask for (ADR 0081), in
 * their language, unlike what platform admins are told (BillingRefused).
 */
final class PlanRequestRefused extends DomainException
{
    public static function notBilled(): self
    {
        return new self(__('The gym isn\'t billed by the platform yet, so it has everything.'));
    }

    public static function onItAlready(): self
    {
        return new self(__('The gym is on this plan already.'));
    }

    public static function notOffered(): self
    {
        return new self(__('This plan isn\'t offered any more. Choose another.'));
    }

    public static function oneWaiting(): self
    {
        return new self(__('The gym has already asked for a plan. Take that request back to ask for another.'));
    }

    public static function answered(): self
    {
        return new self(__('The platform has already answered this request.'));
    }
}

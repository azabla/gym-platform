<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Exceptions;

use DomainException;

/**
 * Anything done at a gym the platform has paused or closed: the staff panel,
 * the staff API and the members app refuse it with this, in the reader's
 * language, and the APIs answer 403 with the code GYM_PAUSED (ADR 0043) or
 * GYM_CLOSED (ADR 0048).
 */
final class GymSuspended extends DomainException
{
    public const CODE = 'GYM_PAUSED';

    public const CODE_CLOSED = 'GYM_CLOSED';

    private function __construct(string $message, public readonly string $apiCode = self::CODE)
    {
        parent::__construct($message);
    }

    /**
     * For the gym's staff, who deal with the platform.
     */
    public static function make(): self
    {
        return new self(__('This gym\'s account is paused for now. Please contact the platform\'s admins.'));
    }

    /**
     * For the gym's members, who deal with the gym.
     */
    public static function forMembers(): self
    {
        return new self(__('This gym isn\'t available in the app for now. Please ask at the gym.'));
    }

    /**
     * For the staff of a gym closed for good.
     */
    public static function closed(): self
    {
        return new self(__('This gym is closed on the platform. Its owners can still download its data for a while.'), self::CODE_CLOSED);
    }

    /**
     * For the members of a gym closed for good.
     */
    public static function closedForMembers(): self
    {
        return new self(__('This gym is no longer in the app.'), self::CODE_CLOSED);
    }

    /**
     * The right one for the gym's staff.
     */
    public static function forStaffOf(bool $closed): self
    {
        return $closed ? self::closed() : self::make();
    }
}

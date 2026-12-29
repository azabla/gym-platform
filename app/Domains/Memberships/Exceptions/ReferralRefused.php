<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Exceptions;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use DomainException;

/**
 * Why a member can't be recorded as having sent someone (ADR 0076). The
 * field names the request field the message belongs to.
 */
final class ReferralRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function unknownCode(): self
    {
        return new self(__('No member has this invite code.'), 'referral_code');
    }

    /**
     * Refer a friend is part of offers, which the gym's platform plan may
     * leave out (ADR 0081).
     */
    public static function notInPackage(): self
    {
        return new self(app(Packages::class)->isHidden(Feature::Offers)
            ? __('The gym switched off offers, and refer a friend with them.')
            : __('The gym\'s platform plan doesn\'t include refer a friend.'), 'referred_by_member_id');
    }

    public static function themselves(): self
    {
        return new self(__('Someone can\'t be sent by themselves.'), 'referred_by_member_id');
    }

    public static function referrerGone(): self
    {
        return new self(__('The member who sent them is archived.'), 'referred_by_member_id');
    }

    public static function notNew(): self
    {
        return new self(__('Only someone new can be sent by a member: this phone number already had a plan here.'), 'referred_by_member_id');
    }

    public static function alreadySent(string $name): self
    {
        return new self(__(':name already sent them.', ['name' => $name]), 'referred_by_member_id');
    }
}

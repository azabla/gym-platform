<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Exceptions;

use Carbon\CarbonImmutable;
use DomainException;

/**
 * An offer for later that can't be scheduled or changed as asked:
 * ScheduledOffer::refusalToSchedule() decides, so the API and the staff
 * panel refuse the same things. The field names the request field the
 * message belongs to. See ADR 0064.
 */
final class ScheduledOfferRefused extends DomainException
{
    private function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    public static function notInTheFuture(): self
    {
        return new self(__('Choose a time in the future, or give the offer now.'), 'send_at');
    }

    public static function endsBeforeItIsGiven(CarbonImmutable $givenOn): self
    {
        return new self(__('The last day can\'t be before the day it is given, :date.', ['date' => $givenOn->translatedFormat('j F Y')]), 'ends_on');
    }

    public static function unreadableDiscount(): self
    {
        return new self(__('Type a percentage such as 20% or an amount such as 500.'), 'discount');
    }

    public static function coversNothing(): self
    {
        return new self(__('Choose at least one thing the code covers.'), 'covers_plans');
    }

    public static function noMembers(): self
    {
        return new self(__('Choose at least one member.'), 'member_ids');
    }

    public static function tooManyMembers(int $most): self
    {
        return new self(__('An offer goes to at most :count members at once. Choose fewer.', ['count' => $most]), 'member_ids');
    }

    public static function audienceTooLarge(int $members, int $most): self
    {
        return new self(__('This audience holds :count members now; an offer goes to at most :most. Narrow it, or choose members.', ['count' => $members, 'most' => $most]), 'audience_id');
    }

    public static function audienceArchived(): self
    {
        return new self(__('This audience is archived. Choose another.'), 'audience_id');
    }

    public static function alreadyGoneOut(): self
    {
        return new self(__('Only an offer that hasn\'t been given or cancelled can be changed.'), 'scheduled_offer');
    }
}

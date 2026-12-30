<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages\Exceptions;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use DomainException;

/**
 * Something the gym's platform plan doesn't include, or allows no more of
 * (ADR 0081). The APIs answer it with 403 and the code.
 */
final class NotInPackage extends DomainException
{
    public const CODE = 'NOT_IN_PACKAGE';

    public const CODE_LIMIT = 'PACKAGE_LIMIT';

    private function __construct(string $message, public readonly string $apiCode = self::CODE)
    {
        parent::__construct($message);
    }

    /**
     * For the gym's staff.
     */
    public static function feature(Feature $feature): self
    {
        return new self(__('The gym\'s platform plan doesn\'t include this: :feature. An owner can ask for a bigger plan.', ['feature' => __($feature->label())]));
    }

    /**
     * For the gym's staff, when its owners switched the feature off (ADR
     * 0082). The apps treat it as any feature the gym doesn't have.
     */
    public static function hidden(Feature $feature): self
    {
        return new self(__('The gym switched this off: :feature. An owner can switch it on in Gym settings.', ['feature' => __($feature->label())]));
    }

    /**
     * For the gym's members, who don't deal with the platform.
     */
    public static function forMembers(): self
    {
        return new self(__('This gym doesn\'t offer this in the app. Please ask at the gym.'));
    }

    /**
     * For the gym's staff, when there is room for fewer than they are adding.
     */
    public static function limit(Limit $limit, int $most, int $room): self
    {
        if ($limit === Limit::Sms) {
            return new self(__('The gym has too few SMS left this month for this text. Its platform plan allows :count a month. An owner can ask for a bigger plan.', ['count' => number_format($most)]), self::CODE_LIMIT);
        }

        $message = match ($limit) {
            Limit::Members => trans_choice('{1} The gym\'s platform plan allows 1 member with a running membership.|[2,*] The gym\'s platform plan allows :count members with a running membership.', $most),
            Limit::Branches => trans_choice('{1} The gym\'s platform plan allows 1 branch.|[2,*] The gym\'s platform plan allows :count branches.', $most),
            Limit::Staff => trans_choice('{1} The gym\'s platform plan allows 1 staff member.|[2,*] The gym\'s platform plan allows :count staff.', $most),
        };

        return new self($message.' '.($room === 0
            ? __('No more can be added. An owner can ask for a bigger plan.')
            : trans_choice('{1} There is room for 1 more. An owner can ask for a bigger plan.|[2,*] There is room for :count more. An owner can ask for a bigger plan.', $room)), self::CODE_LIMIT);
    }
}

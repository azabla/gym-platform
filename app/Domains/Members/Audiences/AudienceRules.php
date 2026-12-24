<?php

declare(strict_types=1);

namespace App\Domains\Members\Audiences;

use InvalidArgumentException;

/**
 * Who is in a saved audience (ADR 0065): the Members list filters, as the
 * list keeps them. A rule left out doesn't narrow the audience; an empty
 * set of rules is not an audience. Being erased is never a rule.
 */
final readonly class AudienceRules
{
    /** The Membership today choices, as the Members list offers them. */
    public const MEMBERSHIP_TODAY = ['active', 'ending', 'expired', 'never'];

    /** The genders, as stored on members. */
    public const GENDERS = ['female', 'male'];

    public function __construct(
        public ?int $homeBranchId = null,
        public ?string $membershipToday = null,
        public ?int $discountGroupId = null,
        public ?string $gender = null,
        public ?string $registeredFrom = null,
        public ?string $registeredTo = null,
        public bool $owes = false,
        public bool $toWinBack = false,
        public bool $missedClasses = false,
        public bool $sentByAMember = false,
        public bool $lateWithAPart = false,
    ) {
        if ($membershipToday !== null && ! in_array($membershipToday, self::MEMBERSHIP_TODAY, true)) {
            throw new InvalidArgumentException("Unknown membership today: {$membershipToday}.");
        }

        if ($gender !== null && ! in_array($gender, self::GENDERS, true)) {
            throw new InvalidArgumentException("Unknown gender: {$gender}.");
        }

        foreach ([$registeredFrom, $registeredTo] as $day) {
            if ($day !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
                throw new InvalidArgumentException("Not a day: {$day}.");
            }
        }
    }

    /**
     * From the stored or sent form, the keys of toArray().
     *
     * @param  array<string, mixed>  $rules
     */
    public static function fromArray(array $rules): self
    {
        $int = fn (string $key): ?int => is_numeric($rules[$key] ?? null) ? (int) $rules[$key] : null;
        $text = fn (string $key): ?string => is_string($rules[$key] ?? null) && $rules[$key] !== '' ? $rules[$key] : null;
        $flag = fn (string $key): bool => filter_var($rules[$key] ?? false, FILTER_VALIDATE_BOOLEAN);

        return new self(
            homeBranchId: $int('home_branch_id'),
            membershipToday: $text('membership_today'),
            discountGroupId: $int('discount_group_id'),
            gender: $text('gender'),
            registeredFrom: $text('registered_from'),
            registeredTo: $text('registered_to'),
            owes: $flag('owes'),
            toWinBack: $flag('to_win_back'),
            missedClasses: $flag('missed_classes'),
            sentByAMember: $flag('sent_by_a_member'),
            lateWithAPart: $flag('late_with_a_part'),
        );
    }

    /**
     * The rules set, by key; those left out aren't there.
     *
     * @return array{home_branch_id?: int, membership_today?: string, discount_group_id?: int, gender?: string, registered_from?: string, registered_to?: string, owes?: true, to_win_back?: true, missed_classes?: true, sent_by_a_member?: true, late_with_a_part?: true}
     */
    public function toArray(): array
    {
        return array_filter([
            'home_branch_id' => $this->homeBranchId,
            'membership_today' => $this->membershipToday,
            'discount_group_id' => $this->discountGroupId,
            'gender' => $this->gender,
            'registered_from' => $this->registeredFrom,
            'registered_to' => $this->registeredTo,
            'owes' => $this->owes ?: null,
            'to_win_back' => $this->toWinBack ?: null,
            'missed_classes' => $this->missedClasses ?: null,
            'sent_by_a_member' => $this->sentByAMember ?: null,
            'late_with_a_part' => $this->lateWithAPart ?: null,
        ], fn (mixed $value): bool => $value !== null);
    }

    public function isEmpty(): bool
    {
        return $this->toArray() === [];
    }
}

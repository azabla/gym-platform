<?php

declare(strict_types=1);

namespace App\Domains\Attendance\Access;

use App\Domains\Attendance\Enums\CheckInDenial;
use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\MembershipStatus;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\GymRules;
use Carbon\CarbonImmutable;

/**
 * The rules at the door, the same for a QR scan and a desk check-in: the
 * branch open now, a membership valid today, not frozen, valid at this branch, with
 * a visit left when it is a visit pack, and no other check-in in the last few
 * minutes, as the gym or the branch set them (GymRules). Money owed doesn't stop anyone; the desk sees it and can ask. See
 * ADR 0011 and ADR 0016.
 */
final class AccessEvaluator
{
    public function __construct(private Visits $visits) {}

    /**
     * Decide for the member at the branch, now, or at an earlier moment for a
     * scan the staff app made offline (ADR 0038): the day, the hours, the
     * membership and the rule on another check-in all follow that moment.
     */
    public function evaluate(Member $member, Branch $branch, ?CarbonImmutable $at = null): AccessDecision
    {
        $at = ($at ?? CarbonImmutable::now())->utc();
        $timezone = $member->organization->timezone;
        $day = CarbonImmutable::parse($at->setTimezone($timezone)->toDateString());
        $membership = Membership::atAGlanceFor([$member->id], $day)->get($member->id);

        $denial = match (true) {
            ! $branch->isOpenAt($at, $timezone) => CheckInDenial::OutsideHours,
            $membership === null => CheckInDenial::MembershipNone,
            default => self::denialForStatus($membership->statusOn($day))
                ?? self::denialForBranch($membership, $branch)
                ?? $this->denialForVisits($membership, $day),
        };

        return new AccessDecision($membership, $denial ?? $this->denialForAnotherCheckIn($member, $branch, $at));
    }

    /**
     * Why a membership in this state lets nobody in, or null when it does.
     * The door list uses it for each day it covers.
     */
    public static function denialForStatus(MembershipStatus $status): ?CheckInDenial
    {
        return match ($status) {
            MembershipStatus::Upcoming, MembershipStatus::Cancelled => CheckInDenial::MembershipNone,
            MembershipStatus::Expired => CheckInDenial::MembershipExpired,
            MembershipStatus::Frozen => CheckInDenial::MembershipFrozen,
            default => null,
        };
    }

    private static function denialForBranch(Membership $membership, Branch $branch): ?CheckInDenial
    {
        return ! $membership->valid_at_all_branches && ! $membership->branches->contains($branch)
            ? CheckInDenial::BranchNotAllowed
            : null;
    }

    /**
     * A visit pack lets the member in on a day it was used already or holds
     * for a booked class, which uses no new visit; on any other day only
     * while a visit is free, the ones held for booked classes kept for them
     * (ADR 0016, 0063).
     */
    private function denialForVisits(Membership $membership, CarbonImmutable $today): ?CheckInDenial
    {
        if ($membership->visit_limit === null) {
            return null;
        }

        $timezone = $membership->organization->timezone;
        if ($this->visits->usedOnDay($membership, $today, $timezone) || $this->visits->heldForDay($membership, $today, $timezone)) {
            return null;
        }

        if (($this->visits->freeOn($timezone, $membership)[$membership->id] ?? 0) > 0) {
            return null;
        }

        return CheckInDenial::VisitsUsedUp;
    }

    private function denialForAnotherCheckIn(Member $member, Branch $branch, CarbonImmutable $at): ?CheckInDenial
    {
        $recentlyLetIn = CheckIn::query()
            ->whereBelongsTo($member)
            ->where('result', CheckInResult::Allowed)
            ->where('checked_in_at', '>', $at->subMinutes(GymRules::at($branch->id, $member->organization_id)->check_in_again_minutes))
            ->where('checked_in_at', '<=', $at)
            ->exists();

        return $recentlyLetIn ? CheckInDenial::AlreadyCheckedIn : null;
    }
}

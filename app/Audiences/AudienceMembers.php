<?php

namespace App\Audiences;

use App\Domains\Announcements\Models\Announcement;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Members\Audiences\AudienceRules;
use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\MemberDiscount;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Staff;
use App\Reports\LapsedMembersReport;
use App\Reports\MembersWhoOweReport;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Who is in an audience (ADR 0065): its rules as a query on members, at
 * the staff member's branches, worked out now. The Members list's filters
 * use the same pieces, so the list and a saved audience always agree. Its
 * rules draw on memberships, payments and class bookings, so it lives
 * outside the domains, like the reports. Run it inside the gym.
 */
final class AudienceMembers
{
    /** Two no-shows in this many days make a member one who missed classes. */
    public const MISSED_CLASSES_DAYS = 30;

    public const MISSED_CLASSES_AT_LEAST = 2;

    /**
     * The members of the audience the staff member reaches: at their
     * branches, still with the gym.
     *
     * @return Builder<Member>
     */
    public static function of(Audience $audience, Staff $for): Builder
    {
        return self::matching($audience->audienceRules(), $for);
    }

    /**
     * Who an announcement goes to, worked out now: its saved audience's
     * members at the poster's branches, or its branch's members with a
     * membership valid today (Announcement::audience()).
     *
     * @return Builder<Member>
     */
    public static function ofAnnouncement(Announcement $announcement): Builder
    {
        if ($announcement->audience_id === null) {
            return $announcement->audience();
        }

        $audience = $announcement->savedAudience()->firstOrFail();
        $postedBy = Staff::query()->withTrashed()->findOrFail($announcement->posted_by_staff_id);

        return self::of($audience, $postedBy);
    }

    /**
     * The members the rules find, at the staff member's branches.
     *
     * @return Builder<Member>
     */
    public static function matching(AudienceRules $rules, Staff $for): Builder
    {
        $gym = $for->organization;
        $today = $gym->today();
        $query = Member::query()->homeAtAnyOf($for->limitedToBranchIds());

        if ($rules->homeBranchId !== null) {
            $query->where('home_branch_id', $rules->homeBranchId);
        }

        if ($rules->membershipToday !== null) {
            self::withMembershipToday($query, $rules->membershipToday, $today);
        }

        if ($rules->discountGroupId !== null) {
            self::inDiscountGroup($query, $rules->discountGroupId);
        }

        if ($rules->gender !== null) {
            $query->where('gender', $rules->gender);
        }

        if ($rules->registeredFrom !== null || $rules->registeredTo !== null) {
            self::registeredBetween($query, $rules->registeredFrom, $rules->registeredTo, $gym->timezone);
        }

        if ($rules->owes) {
            self::owing($query);
        }

        if ($rules->toWinBack) {
            self::toWinBack($query, $today);
        }

        if ($rules->missedClasses) {
            self::missedClasses($query);
        }

        if ($rules->sentByAMember) {
            self::sentByAMember($query);
        }

        if ($rules->lateWithAPart) {
            self::lateWithAPart($query, $today);
        }

        return $query;
    }

    /**
     * Members by their membership today: active, ending in the next 7 days
     * with nothing after, expired with nothing since, or never had one.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function withMembershipToday(Builder $query, ?string $choice, CarbonImmutable $today): Builder
    {
        $day = $today->toDateString();
        $running = Membership::query()->select('member_id')->notCancelled()->where('starts_on', '<=', $day)->where('ends_on', '>=', $day);
        $comingOrRunning = Membership::query()->select('member_id')->notCancelled()->where('ends_on', '>=', $day);
        $any = Membership::query()->select('member_id')->notCancelled();

        return match ($choice) {
            'active' => $query->whereIn('id', $running),
            'ending' => $query->whereIn('id', (clone $running)->where('ends_on', '<=', $today->addDays(7)->toDateString()))
                ->whereNotIn('id', Membership::query()->select('member_id')->notCancelled()->where('starts_on', '>', $day)),
            'expired' => $query->whereIn('id', $any)->whereNotIn('id', $comingOrRunning),
            'never' => $query->whereNotIn('id', $any),
            default => $query,
        };
    }

    /**
     * Members in the discount group.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function inDiscountGroup(Builder $query, int $discountGroupId): Builder
    {
        return $query->whereIn('id', MemberDiscount::query()->select('member_id')->where('discount_group_id', $discountGroupId));
    }

    /**
     * Members registered on those days, the gym's, both included.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function registeredBetween(Builder $query, ?string $from, ?string $to, string $timezone): Builder
    {
        return $query
            ->when($from !== null, fn (Builder $query) => $query->where('created_at', '>=', CarbonImmutable::parse((string) $from, $timezone)->startOfDay()->utc()))
            ->when($to !== null, fn (Builder $query) => $query->where('created_at', '<', CarbonImmutable::parse((string) $to, $timezone)->addDay()->startOfDay()->utc()));
    }

    /**
     * Members with money due.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function owing(Builder $query): Builder
    {
        return $query->whereKey(array_keys(MembersWhoOweReport::owing(null)));
    }

    /**
     * Members to win back: their last membership ended 30 to 90 days ago.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function toWinBack(Builder $query, CarbonImmutable $today): Builder
    {
        return $query->whereKey(array_keys(LapsedMembersReport::lapsed(null, $today)));
    }

    /**
     * Members who didn't come to two classes they booked in the last 30 days.
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function missedClasses(Builder $query): Builder
    {
        return $query->whereIn('id', ClassBooking::query()
            ->where('status', ClassBookingStatus::NoShow)
            ->where('marked_at', '>=', CarbonImmutable::now()->subDays(self::MISSED_CLASSES_DAYS))
            ->groupBy('member_id')
            ->havingRaw('COUNT(*) >= ?', [self::MISSED_CLASSES_AT_LEAST])
            ->select('member_id'));
    }

    /**
     * Members another member sent (ADR 0076).
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function sentByAMember(Builder $query): Builder
    {
        return $query->whereNotNull('referred_by_member_id');
    }

    /**
     * Members late with a part they agreed to pay (ADR 0077).
     *
     * @param  Builder<Member>  $query
     * @return Builder<Member>
     */
    public static function lateWithAPart(Builder $query, CarbonImmutable $today): Builder
    {
        return $query->whereIn('id', PaymentAgreement::query()->withStatusOn(AgreementStatus::Late, $today)->select('member_id'));
    }

    /**
     * How many members are in each of the audiences now, by id, for the
     * staff member: one count query each, for a page of audiences.
     *
     * @param  iterable<Audience>  $audiences
     * @return array<int, int>
     */
    public static function countsOf(iterable $audiences, Staff $for): array
    {
        $counts = [];

        foreach ($audiences as $audience) {
            $counts[$audience->id] = DB::query()->fromSub(self::of($audience, $for)->select('members.id'), 'audience')->count();
        }

        return $counts;
    }
}

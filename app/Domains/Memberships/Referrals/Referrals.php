<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Referrals;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Members who bring their friends (ADR 0076): who sent whom. A friend is
 * someone new to the gym, first perhaps as a lead, and the first member
 * recorded as sending them stays. What each side gets is the gym's
 * ReferralTerms, given as a promo code of their own.
 */
final class Referrals
{
    /** How long the friend has to use their welcome code. */
    public const WELCOME_FOR_DAYS = 30;

    /** How long the member has: they may have just renewed. */
    public const REWARD_FOR_DAYS = 90;

    /**
     * Record the member who sent the friend, already registered, and give
     * the friend their welcome code, if the gym gives one.
     *
     * @throws ReferralRefused
     */
    public static function recordFor(Member $friend, Member $referrer): void
    {
        DB::transaction(function () use ($friend, $referrer): void {
            // Two people recording it at once wait for each other here.
            $current = Member::query()->whereKey($friend->id)->lockForUpdate()->firstOrFail();

            if ($current->referred_by_member_id === $referrer->id) {
                return;
            }

            $refusal = $current->referred_by_member_id !== null
                ? ReferralRefused::alreadySent((string) $current->referredBy?->full_name)
                : self::refusalToRecord((string) $friend->getAttribute('phone'), $referrer);

            if ($refusal !== null) {
                throw $refusal;
            }

            self::link($friend, $referrer);
            self::welcome($friend);
        });
    }

    /**
     * The friend was just registered: when they were a lead a member sent,
     * by their phone, that member sent them as a member too. A lead no
     * longer new or whose member is gone passes nothing on.
     */
    public static function recordFromTheirLead(Member $friend): void
    {
        $referrer = $friend->referred_by_member_id === null ? self::whoSentTheLeadOf($friend->organization_id, (string) $friend->getAttribute('phone')) : null;

        if ($referrer !== null && self::refusalToSend((string) $friend->getAttribute('phone'), $referrer) === null) {
            self::recordFor($friend, $referrer);
        }
    }

    /**
     * The friend bought the plan before anyone passed on who sent their
     * lead, as in the app: they are sent by that member all the same, if
     * this is their first real plan. Called inside the membership's own
     * transaction.
     */
    public static function recordWithTheirFirstPlan(Member $friend, Membership $membership): void
    {
        $referrer = $friend->referred_by_member_id === null ? self::whoSentTheLeadOf($friend->organization_id, (string) $friend->getAttribute('phone')) : null;

        if ($referrer !== null && self::refusalToSend((string) $friend->getAttribute('phone'), $referrer, $membership) === null) {
            self::link($friend, $referrer);
        }
    }

    /**
     * The membership is paid in full: when it is the first real plan of a
     * friend a member sent, give that member their reward, once a friend.
     * Not to a member archived since.
     */
    public static function reward(Membership $membership): ?PromoCode
    {
        return DB::transaction(function () use ($membership): ?PromoCode {
            // Two payments at once wait for each other here, so one gives the code.
            $friend = Member::query()->withTrashed()->whereKey($membership->member_id)->lockForUpdate()->firstOrFail();
            $referrer = $friend->referredBy;
            $gym = Organization::query()->findOrFail($membership->organization_id);
            $reward = ReferralTerms::of($gym)->reward;

            if ($reward === null || $referrer === null || $referrer->trashed() || $referrer->isBeingErased()
                || ! self::isTheirFirstRealPlan($membership) || self::gave($referrer, $friend)) {
                return null;
            }

            return self::give($referrer, $reward, $friend, $gym, self::REWARD_FOR_DAYS, Coverage::All);
        });
    }

    /**
     * Why the member can't have sent someone with the phone, or null when
     * they can. With a membership, that one isn't held against them.
     */
    public static function refusalToSend(string $phone, Member $referrer, ?Membership $leavingOut = null): ?ReferralRefused
    {
        return match (true) {
            ! app(Packages::class)->includes(Feature::Offers) => ReferralRefused::notInPackage(),
            $phone === (string) $referrer->getAttribute('phone') => ReferralRefused::themselves(),
            $referrer->trashed() || $referrer->isBeingErased() => ReferralRefused::referrerGone(),
            self::hadARealPlan($referrer->organization_id, $phone, $leavingOut) => ReferralRefused::notNew(),
            default => null,
        };
    }

    /**
     * Why the member can't be recorded as sending the person with the phone:
     * they can't have sent them, or another member sent them as a lead
     * first, who stays.
     */
    public static function refusalToRecord(string $phone, Member $referrer): ?ReferralRefused
    {
        $refusal = self::refusalToSend($phone, $referrer);
        $first = $refusal === null ? self::whoSentTheLeadOf($referrer->organization_id, $phone) : null;

        return $first === null || $first->is($referrer) || self::refusalToSend($phone, $first) !== null
            ? $refusal
            : ReferralRefused::alreadySent($first->full_name);
    }

    /**
     * Whether staff may still record who sent the member: nobody is, and
     * they never had a real plan.
     */
    public static function canStillBeSent(Member $friend): bool
    {
        return $friend->referred_by_member_id === null
            && ! self::hadARealPlan($friend->organization_id, (string) $friend->getAttribute('phone'), null);
    }

    /**
     * How the member's friends went: the people they sent, as leads or
     * members, each phone once; those who bought a real plan; and the
     * rewards given for them.
     *
     * @return array{sent: int, joined: int, rewarded: int}
     */
    public static function countsFor(Member $referrer): array
    {
        $friends = Member::query()->withTrashed()->where('referred_by_member_id', $referrer->id);
        $leads = Lead::query()->where('referred_by_member_id', $referrer->id);

        return [
            'sent' => $friends->clone()->toBase()->pluck('phone')->merge($leads->toBase()->pluck('phone'))->unique()->count(),
            'joined' => self::realPlansOf(Membership::query())->whereIn('member_id', $friends->clone()->select('id'))->distinct()->count('member_id'),
            'rewarded' => self::rewardsOf($referrer)->count(),
        ];
    }

    /**
     * The codes the member got for friends they sent, archived since or not.
     *
     * @return Builder<PromoCode>
     */
    public static function rewardsOf(Member $referrer): Builder
    {
        return PromoCode::query()
            ->withTrashed()
            ->where('member_id', $referrer->id)
            ->whereNotNull('referred_member_id')
            ->where('referred_member_id', '!=', $referrer->id);
    }

    /**
     * Each member's first real plan, by member id, for those who had one.
     *
     * @param  list<int>  $memberIds
     * @return array<int, Membership>
     */
    public static function firstRealPlansOf(array $memberIds): array
    {
        $firsts = [];

        foreach (self::realPlansOf(Membership::query())->whereIn('member_id', $memberIds)->with(['plan' => fn ($plan) => $plan->withTrashed()])->orderBy('id')->get() as $membership) {
            $firsts[$membership->member_id] ??= $membership;
        }

        return $firsts;
    }

    private static function isTheirFirstRealPlan(Membership $membership): bool
    {
        $first = self::realPlansOf(Membership::query())->where('member_id', $membership->member_id)->orderBy('id')->first();

        while ($first?->changedTo !== null) {
            $first = $first->changedTo;
        }

        return $first?->is($membership) === true;
    }

    private static function welcome(Member $friend): void
    {
        $gym = Organization::query()->findOrFail($friend->organization_id);
        $welcome = ReferralTerms::of($gym)->welcome;

        if ($welcome !== null && ! self::gave($friend, $friend)) {
            self::give($friend, $welcome, $friend, $gym, self::WELCOME_FOR_DAYS, Coverage::None);
        }
    }

    /**
     * Whether the member was given their code for the friend, archived since
     * or not.
     */
    private static function gave(Member $to, Member $friend): bool
    {
        return PromoCode::query()->withTrashed()->where('member_id', $to->id)->where('referred_member_id', $friend->id)->exists();
    }

    private static function give(Member $to, string $discount, Member $friend, Organization $gym, int $days, Coverage $trainingAndPasses): PromoCode
    {
        return PromoCode::giveTo(
            $to,
            $discount,
            null,
            $gym->today(),
            endsOn: $gym->today()->addDays($days),
            training: $trainingAndPasses,
            classPasses: $trainingAndPasses,
            // One name, so the discount figures count them together (ADR 0062).
            offer: __('Refer a friend', [], $gym->messageLanguage()->value),
            forFriend: $friend,
        );
    }

    /**
     * Whether anyone with the phone had a real plan at the gym, archived
     * members included.
     */
    private static function hadARealPlan(int $organizationId, string $phone, ?Membership $leavingOut): bool
    {
        return self::realPlansOf(Membership::query())
            ->where('organization_id', $organizationId)
            ->whereHas('member', fn (Builder $query) => $query->withTrashed()->where('phone', $phone))
            ->when($leavingOut !== null, fn (Builder $query) => $query->whereKeyNot($leavingOut?->id))
            ->exists();
    }

    /**
     * Memberships of real plans: paid for, not a trial and not one sold to
     * walk-ins, so a day pass doesn't count as joining.
     *
     * @param  Builder<Membership>  $memberships
     * @return Builder<Membership>
     */
    private static function realPlansOf(Builder $memberships): Builder
    {
        return $memberships
            ->notCancelled()
            ->where('price_minor', '>', 0)
            ->whereHas('plan', fn (Builder $query) => $query->withTrashed()->where('for_trials', false)->where('sold_to_walk_ins', false));
    }

    private static function whoSentTheLeadOf(int $organizationId, string $phone): ?Member
    {
        return Lead::query()
            ->where('organization_id', $organizationId)
            ->where('phone', $phone)
            ->whereNotNull('referred_by_member_id')
            ->orderByDesc('id')
            ->first()
            ?->referredBy;
    }

    private static function link(Member $friend, Member $referrer): void
    {
        $friend->forceFill(['referred_by_member_id' => $referrer->id, 'referred_at' => CarbonImmutable::now()])->save();
        $friend->unsetRelation('referredBy');
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Referrals;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Exceptions\ReferralRefused;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Members who bring their friends (ADR 0076): who sent whom. A friend is
 * someone new to the gym, first perhaps as a lead, and the first member
 * recorded as sending them stays.
 */
final class Referrals
{
    /**
     * Record the member who sent the friend, already registered.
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
                : self::refusalToSend((string) $friend->getAttribute('phone'), $referrer);

            if ($refusal !== null) {
                throw $refusal;
            }

            self::link($friend, $referrer);
        });
    }

    /**
     * The friend was just registered: when they were a lead a member sent,
     * by their phone, that member sent them as a member too. A lead no
     * longer new or whose member is gone passes nothing on.
     */
    public static function recordFromTheirLead(Member $friend): void
    {
        $referrer = $friend->referred_by_member_id === null ? self::whoSentTheLeadOf($friend) : null;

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
        $referrer = $friend->referred_by_member_id === null ? self::whoSentTheLeadOf($friend) : null;

        if ($referrer !== null && self::refusalToSend((string) $friend->getAttribute('phone'), $referrer, $membership) === null) {
            self::link($friend, $referrer);
        }
    }

    /**
     * Why the member can't have sent someone with the phone, or null when
     * they can. With a membership, that one isn't held against them.
     */
    public static function refusalToSend(string $phone, Member $referrer, ?Membership $leavingOut = null): ?ReferralRefused
    {
        return match (true) {
            $phone === (string) $referrer->getAttribute('phone') => ReferralRefused::themselves(),
            $referrer->trashed() || $referrer->isBeingErased() => ReferralRefused::referrerGone(),
            self::hadARealPlan($referrer->organization_id, $phone, $leavingOut) => ReferralRefused::notNew(),
            default => null,
        };
    }

    /**
     * Whether the membership is of a real plan: paid for, not a trial and
     * not one sold to walk-ins, so a day pass doesn't count as joining.
     */
    public static function isARealPlan(Membership $membership): bool
    {
        return self::realPlansOf(Membership::query())->whereKey($membership->id)->exists();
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

    private static function whoSentTheLeadOf(Member $friend): ?Member
    {
        return Lead::query()
            ->where('organization_id', $friend->organization_id)
            ->where('phone', (string) $friend->getAttribute('phone'))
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

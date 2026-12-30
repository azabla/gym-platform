<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\MembershipStatus;
use App\Domains\Memberships\Events\MembershipFreezeEnded;
use App\Domains\Memberships\Events\MembershipFrozen;
use App\Domains\Memberships\Exceptions\MembershipRefused;
use App\Domains\Memberships\Policies\MembershipPolicy;
use App\Domains\Memberships\Pricing\PriceChoice;
use App\Domains\Memberships\Pricing\UnusedPart;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * A plan sold to a member for set dates, from starts_on through ends_on. The
 * plan's price, freeze days and the branches it is valid at are copied when it
 * is sold, and owners and managers may sell it at a discount. A member has at
 * most one membership on any day (cancelled ones don't count), which the
 * database enforces. Freezing it moves its end date later. See ADR 0006 and ADR 0007.
 * Changing it to another plan ends it the day before and leaves its unused
 * part unowed (ADR 0078).
 *
 * @property Money $list_price The plan's price on the day of sale (list_price_minor and currency).
 * @property Money $price What the member paid (price_minor and currency).
 * @property int|null $unused_minor What the unused part was worth when it was changed to another plan, null unless it was.
 */
#[UseFactory(MembershipFactory::class)]
#[UsePolicy(MembershipPolicy::class)]
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use BelongsToOrganization, HasFactory;

    /** The longest a single freeze can last. */
    public const MOST_DAYS_FROZEN_AT_ONCE = 366;

    /**
     * The same default as the database column, so a new membership knows it before it is saved.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'valid_at_all_branches' => true,
        'freeze_days_allowed' => 0,
        'sold_in_app' => false,
    ];

    /**
     * Sell the plan to the member, starting on the given day, at the plan's
     * price less the discount, if any: one staff typed, a promo code's (ADR
     * 0030) or a discount group's (ADR 0032). The membership belongs to the
     * member's gym, and its end date, list price and branches come from the
     * plan.
     */
    public static function sell(Member $member, Plan $plan, CarbonImmutable $startsOn, Staff $soldBy, ?Discount $discount = null, ?PromoCode $promoCode = null, ?DiscountGroup $discountGroup = null): self
    {
        $discount = $promoCode?->discount() ?? $discountGroup?->discount() ?? $discount;

        return self::record($member, $plan, $startsOn, $soldBy, $plan->price, $discount?->appliedTo($plan->price) ?? $plan->price, $discount?->reason, $promoCode, $promoCode === null ? $discountGroup : null);
    }

    /**
     * Sell at the price Pricing chose: the plan's, or its discount group's or
     * promo code's (ADR 0032).
     */
    public static function sellAt(PriceChoice $priceChoice, Member $member, Plan $plan, CarbonImmutable $startsOn, Staff $soldBy): self
    {
        return self::sell($member, $plan, $startsOn, $soldBy, promoCode: $priceChoice->promoCode, discountGroup: $priceChoice->discountGroup);
    }

    /**
     * The member bought the plan in their app and paid the given price for it,
     * so no staff member sold it. The price is what the member paid, even if
     * the plan's price changed since. With a promo code or a discount group,
     * the list price is the plan's price when they started buying (ADR 0013,
     * ADR 0030 and ADR 0032).
     */
    public static function buyInApp(Member $member, Plan $plan, CarbonImmutable $startsOn, Money $pricePaid, ?PromoCode $promoCode = null, ?Money $listPrice = null, ?DiscountGroup $discountGroup = null): self
    {
        $discounted = $promoCode !== null || $discountGroup !== null;
        $listPrice = $discounted ? ($listPrice ?? $pricePaid) : $pricePaid;
        $discountReason = $listPrice->isGreaterThan($pricePaid) ? ($promoCode?->discountReason() ?? $discountGroup?->discountReason()) : null;

        return self::record($member, $plan, $startsOn, null, $listPrice, $pricePaid, $discountReason, $promoCode, $promoCode === null ? $discountGroup : null);
    }

    /**
     * Record a membership the member had before their gym joined the
     * platform, as the gym's import brings it in (ADR 0044): at the plan's
     * price, from the given day, which may be in the past, to the given end,
     * or the plan's length when none is given. The staff member who ran the
     * import is its seller. See refusalToBringIn().
     */
    public static function bringIn(Member $member, Plan $plan, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, Staff $broughtInBy): self
    {
        return self::record($member, $plan, $startsOn, $broughtInBy, $plan->price, $plan->price, null, endsOn: $endsOn, broughtIn: true);
    }

    private static function record(Member $member, Plan $plan, CarbonImmutable $startsOn, ?Staff $soldBy, Money $listPrice, Money $price, ?string $discountReason, ?PromoCode $promoCode = null, ?DiscountGroup $discountGroup = null, ?CarbonImmutable $endsOn = null, bool $broughtIn = false): self
    {
        return DB::transaction(function () use ($member, $plan, $startsOn, $soldBy, $listPrice, $price, $discountReason, $promoCode, $discountGroup, $endsOn, $broughtIn): self {
            $membership = new self;
            $membership->organization()->associate($member->organization_id);
            $membership->member()->associate($member);
            $membership->plan()->associate($plan);
            $membership->soldBy()->associate($soldBy);
            $membership->sold_in_app = $soldBy === null;
            $membership->starts_on = $startsOn;
            $membership->ends_on = $endsOn ?? $plan->endsOnFor($startsOn);
            $membership->list_price = $listPrice;
            $membership->price = $price;
            $membership->discount_reason = $discountReason;
            $membership->promoCode()->associate($promoCode);
            $membership->discountGroup()->associate($discountGroup);
            $membership->freeze_days_allowed = $plan->freeze_days_allowed;
            $membership->visit_limit = $plan->visit_limit;
            $membership->valid_at_all_branches = $plan->available_at_all_branches;
            $membership->save();

            if (! $plan->available_at_all_branches) {
                $membership->branches()->syncWithPivotValues(
                    $plan->branches->modelKeys(),
                    ['organization_id' => $membership->organization_id],
                );
            }

            // Who sold what at which price, flagged when backdated or below the plan's price (ADR 0046).
            // An import brings in memberships that began long ago, so those aren't flagged.
            $backdated = $startsOn->lessThan(Organization::query()->findOrFail($member->organization_id)->today());
            $discounted = $listPrice->isGreaterThan($price) || $price->isLessThan($plan->price);
            Activity::record(ActivityAction::MembershipSold, $membership, $soldBy, $member->home_branch_id, [
                'plan' => $plan->name,
                'starts_on' => $startsOn,
                'ends_on' => $membership->ends_on,
                'list_price' => $listPrice,
                'price' => $price,
                'plan_price' => $plan->price,
                'discount_reason' => $discountReason,
                'promo_code' => $promoCode?->code,
                'in_app' => $soldBy === null,
                'brought_in' => $broughtIn,
                'backdated' => $backdated,
                'discounted' => $discounted,
            ], flagged: ! $broughtIn && ($backdated || $discounted));

            // A lead who buys a plan has joined (ADR 0075); a trial or a membership brought in isn't joining.
            if (! $plan->for_trials && ! $broughtIn) {
                Lead::joinedWith($membership, $member);
            }

            return $membership;
        });
    }

    /**
     * The first day a new membership for the member can start: today, or the
     * day after their last membership ends if that is later.
     */
    public static function firstFreeDayFor(Member $member, CarbonImmutable $today): CarbonImmutable
    {
        $lastEndsOn = static::query()->whereBelongsTo($member)->notCancelled()->max('ends_on');

        if ($lastEndsOn === null) {
            return $today;
        }

        $dayAfterLastEnds = CarbonImmutable::parse((string) $lastEndsOn)->addDay();

        return $dayAfterLastEnds->greaterThan($today) ? $dayAfterLastEnds : $today;
    }

    /**
     * Why the plan can't be sold to the member from that day, or null when it
     * can: it must fit around the member's other memberships, and a plan for
     * trials is given only through a lead's Start trial (ADR 0075).
     */
    public static function refusalToSell(Member $member, Plan $plan, CarbonImmutable $startsOn, CarbonImmutable $today): ?MembershipRefused
    {
        if ($plan->for_trials) {
            return MembershipRefused::planForTrials();
        }

        return self::refusalToCover($member, $startsOn, $plan->endsOnFor($startsOn), $today);
    }

    /**
     * Why a membership the member had before the gym joined can't be brought
     * in, or null when it can: it must end on or after its first day, and fit
     * around the member's other memberships (ADR 0044).
     */
    public static function refusalToBringIn(Member $member, Plan $plan, CarbonImmutable $startsOn, ?CarbonImmutable $endsOn, CarbonImmutable $today): ?MembershipRefused
    {
        $endsOn ??= $plan->endsOnFor($startsOn);

        if ($endsOn->lessThan($startsOn)) {
            return MembershipRefused::endsBeforeItStarts();
        }

        return self::refusalToCover($member, $startsOn, $endsOn, $today);
    }

    /**
     * Why the member can't have a membership from the first day to the last,
     * or null when they can: no other membership of theirs may overlap it.
     */
    private static function refusalToCover(Member $member, CarbonImmutable $startsOn, CarbonImmutable $endsOn, CarbonImmutable $today): ?MembershipRefused
    {
        $clash = static::query()
            ->whereBelongsTo($member)
            ->notCancelled()
            ->overlapping($startsOn, $endsOn)
            ->orderBy('starts_on')
            ->first();

        return $clash === null ? null : MembershipRefused::clashesWith($clash, static::firstFreeDayFor($member, $today));
    }

    /**
     * For each of the members who have one, the membership that best shows where
     * they stand today: the one valid today, otherwise the next one coming up,
     * otherwise the last one that ended. One query for all the members, keyed by
     * member id.
     *
     * @param  array<int, int>  $memberIds
     * @return Collection<array-key, static>
     */
    public static function atAGlanceFor(array $memberIds, CarbonImmutable $today): Collection
    {
        $day = $today->toDateString();

        return static::query()
            ->selectRaw('DISTINCT ON (member_id) *')
            ->whereIn('member_id', $memberIds)
            ->notCancelled()
            ->orderBy('member_id')
            ->orderByRaw('CASE WHEN starts_on <= ? AND ends_on >= ? THEN 0 WHEN starts_on > ? THEN 1 ELSE 2 END', [$day, $day, $day])
            ->orderByRaw('CASE WHEN starts_on > ? THEN starts_on END', [$day])
            ->orderByDesc('ends_on')
            ->with(['plan', 'branches', 'freezes'])
            ->get()
            ->keyBy('member_id');
    }

    /**
     * Why the membership can't be frozen from the first day through the last,
     * or null when it can. The freeze must start while the membership runs,
     * not overlap another freeze, and stay within the freeze days its plan
     * allowed, unless the staff member may go beyond them. A member freezing
     * in the app gives the gym's today as the earliest first day: only staff
     * date a freeze in the past (ADR 0026).
     */
    public function refusalToFreeze(CarbonImmutable $firstDay, CarbonImmutable $lastDay, bool $mayGoBeyondAllowance, ?CarbonImmutable $notBefore = null): ?MembershipRefused
    {
        if ($this->cancelled_at !== null) {
            return MembershipRefused::cancelled();
        }

        if ($notBefore !== null && $firstDay->isBefore($notBefore)) {
            return MembershipRefused::freezeInThePast();
        }

        if ($lastDay->isBefore($firstDay)) {
            return MembershipRefused::freezeEndsBeforeItStarts();
        }

        $days = (int) $firstDay->diffInDays($lastDay) + 1;

        if ($days > self::MOST_DAYS_FROZEN_AT_ONCE) {
            return MembershipRefused::freezeTooLong(self::MOST_DAYS_FROZEN_AT_ONCE);
        }

        if ($firstDay->isBefore($this->starts_on) || $firstDay->isAfter($this->ends_on)) {
            return MembershipRefused::freezeOutsideTheMembership($this);
        }

        $otherFreeze = $this->freezes()
            ->where('starts_on', '<=', $lastDay->toDateString())
            ->where('ends_on', '>=', $firstDay->toDateString())
            ->first();

        if ($otherFreeze !== null) {
            return MembershipRefused::alreadyFrozen($otherFreeze);
        }

        $daysLeft = $this->freeze_days_allowed - $this->freezeDaysUsed();

        if ($days > $daysLeft && ! $mayGoBeyondAllowance) {
            return MembershipRefused::noFreezeDaysLeft($daysLeft);
        }

        return null;
    }

    /**
     * Why the freeze can't end early, or null when it can: only a freeze still
     * to come or going on today, of a membership that isn't cancelled.
     */
    public function refusalToEndFreeze(MembershipFreeze $freeze, CarbonImmutable $today): ?MembershipRefused
    {
        if ($this->cancelled_at !== null) {
            return MembershipRefused::cancelled();
        }

        return $freeze->ends_on->isBefore($today) ? MembershipRefused::freezeAlreadyEnded() : null;
    }

    /**
     * Why the membership can't be cancelled, or null when it can: only one
     * that is going on or still to come.
     */
    public function refusalToCancel(CarbonImmutable $today): ?MembershipRefused
    {
        return match ($this->statusOn($today)) {
            MembershipStatus::Cancelled => MembershipRefused::alreadyCancelled(),
            MembershipStatus::Expired => MembershipRefused::alreadyEnded(),
            default => null,
        };
    }

    /**
     * Pause the membership from the first day through the last. Its end date
     * moves later by the number of frozen days, and so does every membership of
     * the member queued after it. No staff member means the member froze it
     * themselves, in the app (ADR 0026).
     */
    public function freeze(CarbonImmutable $firstDay, CarbonImmutable $lastDay, string $reason, ?Staff $frozenBy): MembershipFreeze
    {
        return DB::transaction(function () use ($firstDay, $lastDay, $reason, $frozenBy): MembershipFreeze {
            $days = (int) $firstDay->diffInDays($lastDay) + 1;

            $this->moveQueuedMemberships($days);
            $this->ends_on = $this->ends_on->addDays($days);
            $this->save();

            $freeze = new MembershipFreeze;
            $freeze->organization()->associate($this->organization_id);
            $freeze->membership()->associate($this);
            $freeze->frozenBy()->associate($frozenBy);
            $freeze->starts_on = $firstDay;
            $freeze->ends_on = $lastDay;
            $freeze->reason = $reason;
            $freeze->save();

            $this->unsetRelation('freezes');

            if ($frozenBy !== null) {
                Activity::record(ActivityAction::MembershipFrozen, $this, $frozenBy, $this->homeBranchIdOfTheMember(), [
                    'starts_on' => $firstDay,
                    'ends_on' => $lastDay,
                    'days' => $days,
                    'reason' => $reason,
                    'membership_ends_on' => $this->ends_on,
                ]);
            }

            MembershipFrozen::dispatch($freeze);

            return $freeze;
        });
    }

    /**
     * End the freeze early because the member is back today. It then ends
     * yesterday, or is removed if it hadn't started yet. The days that are no
     * longer frozen come off this membership's end date, and off every
     * membership of the member queued after it. No staff member means the
     * member ended it themselves, in the app (ADR 0026).
     */
    public function endFreeze(MembershipFreeze $freeze, CarbonImmutable $today, ?Staff $endedBy): void
    {
        DB::transaction(function () use ($freeze, $today, $endedBy): void {
            if ($freeze->starts_on->isBefore($today)) {
                $daysNoLongerFrozen = (int) $today->diffInDays($freeze->ends_on) + 1;
                $freeze->ends_on = $today->subDay();
                $freeze->save();
            } else {
                $daysNoLongerFrozen = $freeze->days();
                $freeze->delete();
            }

            $this->ends_on = $this->ends_on->subDays($daysNoLongerFrozen);
            $this->save();
            $this->moveQueuedMemberships(-$daysNoLongerFrozen);

            $this->unsetRelation('freezes');

            MembershipFreezeEnded::dispatch($this, $endedBy === null);
        });
    }

    /**
     * Give back the days the gym was paused (ADR 0048): the end date moves
     * later by the paused days that fell within the membership, and so does
     * every membership of the member queued after it, which then no longer
     * falls within the pause. Nobody did it by hand, so no staff member is
     * named in the money log.
     *
     * @return int the days it was extended by, 0 when the pause didn't touch it
     */
    public function extendForPause(CarbonImmutable $firstPausedDay, CarbonImmutable $lastPausedDay): int
    {
        if ($this->cancelled_at !== null) {
            return 0;
        }

        $from = $this->starts_on->max($firstPausedDay);
        $until = $this->ends_on->min($lastPausedDay);

        if ($until->lessThan($from)) {
            return 0;
        }

        $days = (int) $from->diffInDays($until) + 1;

        DB::transaction(function () use ($days, $firstPausedDay, $lastPausedDay): void {
            $this->moveQueuedMemberships($days);
            $was = $this->ends_on;
            $this->ends_on = $this->ends_on->addDays($days);
            $this->save();

            Activity::record(ActivityAction::MembershipExtendedForPause, $this, null, $this->homeBranchIdOfTheMember(), [
                'days' => $days,
                'paused_from' => $firstPausedDay,
                'paused_until' => $lastPausedDay,
                'from' => $was,
                'membership_ends_on' => $this->ends_on,
            ]);
        });

        return $days;
    }

    /**
     * How many days the membership has been frozen in total.
     */
    public function freezeDaysUsed(): int
    {
        return (int) $this->freezes->sum(fn (MembershipFreeze $freeze): int => $freeze->days());
    }

    public function isFrozenOn(CarbonImmutable $day): bool
    {
        return $this->freezes->contains(fn (MembershipFreeze $freeze): bool => $freeze->covers($day));
    }

    /**
     * Cancel the membership. It stays on record but no longer counts, so its days
     * are free for another membership, and nothing more is due on it. Money already
     * paid towards it can be refunded in Billing.
     */
    public function cancel(Staff $cancelledBy, string $reason): void
    {
        DB::transaction(function () use ($cancelledBy, $reason): void {
            $this->cancelled_at = CarbonImmutable::now();
            $this->cancelledBy()->associate($cancelledBy);
            $this->cancellation_reason = $reason;
            $this->save();

            Activity::record(ActivityAction::MembershipCancelled, $this, $cancelledBy, $this->homeBranchIdOfTheMember(), [
                'plan' => Plan::query()->acrossOrganizations()->withTrashed()->whereKey($this->plan_id)->value('name'),
                'price' => $this->price,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * Why the membership can't be changed to the plan, or null when it can: it
     * must be going on or still to come, its member not archived, and the plan
     * another one on sale at the member's home branch (ADR 0078).
     */
    public function refusalToChangeTo(Plan $plan, CarbonImmutable $today): ?MembershipRefused
    {
        return match (true) {
            $this->cancelled_at !== null => MembershipRefused::cancelled(),
            $this->statusOn($today) === MembershipStatus::Expired => MembershipRefused::alreadyEnded(),
            $this->member()->firstOrFail()->trashed() => MembershipRefused::memberArchived(),
            $plan->for_trials => MembershipRefused::planForTrials(),
            $plan->id === $this->plan_id => MembershipRefused::alreadyOnThePlan(),
            ! Plan::query()->onSaleAt((int) $this->homeBranchIdOfTheMember())->whereKey($plan->id)->exists() => MembershipRefused::planNotSoldAtTheirBranch(),
            default => null,
        };
    }

    /**
     * The day a plan it is changed to starts: today, or its own first day
     * when that is still to come.
     */
    public function changesOn(CarbonImmutable $today): CarbonImmutable
    {
        return $this->starts_on->max($today);
    }

    /**
     * Change the membership to another plan, which starts today for its full
     * length, at the price Pricing chose or a discount staff typed (ADR 0078).
     * This one ends yesterday, or is cancelled when it has no day before the
     * change, and its freezes from then on are ended. Memberships queued after
     * it move to follow the new one. Its unused part is no longer owed; the
     * money paid for it is moved by Billing, so call it only through
     * PlanChange::make(), which logs it too. See refusalToChangeTo().
     */
    public function changeTo(Plan $plan, PriceChoice|Discount $price, Staff $changedBy, CarbonImmutable $today): self
    {
        return DB::transaction(function () use ($plan, $price, $changedBy, $today): self {
            $changesOn = $this->changesOn($today);
            $unused = UnusedPart::of($this, $today);
            $daysLater = (int) $this->ends_on->diffInDays($plan->endsOnFor($changesOn));

            $this->endFreezesFrom($changesOn);

            if ($this->starts_on->isBefore($changesOn)) {
                $this->ends_on = $changesOn->subDay();
            } else {
                $this->cancelled_at = CarbonImmutable::now();
                $this->cancelledBy()->associate($changedBy);
                $this->cancellation_reason = __('Changed to :plan.', ['plan' => $plan->name]);
            }

            $this->save();
            $this->moveQueuedMemberships($daysLater);

            $member = $this->member()->firstOrFail();
            $new = $price instanceof Discount
                ? self::sell($member, $plan, $changesOn, $changedBy, $price)
                : self::sellAt($price, $member, $plan, $changesOn, $changedBy);

            $this->changedTo()->associate($new);
            $this->unused_minor = $unused->value->minor;
            $this->save();

            return $new;
        });
    }

    /**
     * What the member owes for the membership in all, paid or not: its price,
     * less the unused part once it was changed to another plan.
     */
    public function charged(): Money
    {
        return $this->price->subtract($this->unusedValue());
    }

    /**
     * What the part not used was worth when it was changed to another plan,
     * nothing unless it was.
     */
    public function unusedValue(): Money
    {
        return Money::ofMinor($this->unused_minor ?? 0, $this->price->currency);
    }

    /**
     * The member's home branch, for the money log: read by id, so it works
     * outside a request too.
     */
    private function homeBranchIdOfTheMember(): ?int
    {
        $branchId = Member::query()->acrossOrganizations()->withTrashed()->whereKey($this->member_id)->value('home_branch_id');

        return $branchId === null ? null : (int) $branchId;
    }

    /**
     * The member it was sold to, even if they have been archived since.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /**
     * The plan that was sold, even if it has been archived since.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function soldBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'sold_by_staff_id')->withTrashed();
    }

    /**
     * The promo code it was sold with, if any (ADR 0030).
     *
     * @return BelongsTo<PromoCode, $this>
     */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class)->withTrashed();
    }

    /**
     * The discount group whose price it was sold at, if any (ADR 0032).
     *
     * @return BelongsTo<DiscountGroup, $this>
     */
    public function discountGroup(): BelongsTo
    {
        return $this->belongsTo(DiscountGroup::class)->withTrashed();
    }

    /**
     * The membership it was changed to, if it was (ADR 0078).
     *
     * @return BelongsTo<self, $this>
     */
    public function changedTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'changed_to_id');
    }

    /**
     * The membership it was changed from, if it was (ADR 0078).
     *
     * @return HasOne<self, $this, self|null>
     */
    public function changedFrom(): HasOne
    {
        return $this->hasOne(self::class, 'changed_to_id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'cancelled_by_staff_id')->withTrashed();
    }

    /**
     * The branches this membership is valid at, copied from its plan when it was
     * sold. Ignored while it is valid at all branches.
     *
     * @return BelongsToMany<Branch, $this>
     */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    /** @return HasMany<MembershipFreeze, $this> */
    public function freezes(): HasMany
    {
        return $this->hasMany(MembershipFreeze::class)->orderBy('starts_on');
    }

    public function statusOn(CarbonImmutable $day): MembershipStatus
    {
        return match (true) {
            $this->cancelled_at !== null => MembershipStatus::Cancelled,
            $this->starts_on->isAfter($day) => MembershipStatus::Upcoming,
            $this->ends_on->isBefore($day) => MembershipStatus::Expired,
            $this->isFrozenOn($day) => MembershipStatus::Frozen,
            default => MembershipStatus::Active,
        };
    }

    /**
     * Memberships that count: not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notCancelled(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * Memberships of members whose home branch is any of the branches,
     * archived members included; every one when the branches are null (every
     * branch). See ADR 0025.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function ofMembersAtAnyOf(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->whereIn('member_id', Member::query()->withTrashed()->homeAtAnyOf($branchIds)->select('id'));
        }
    }

    /**
     * Memberships with at least one day from the first day through the last.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function overlapping(Builder $query, CarbonImmutable $firstDay, CarbonImmutable $lastDay): void
    {
        $query->where('starts_on', '<=', $lastDay->toDateString())
            ->where('ends_on', '>=', $firstDay->toDateString());
    }

    /**
     * End the freezes from the day on: one going on ends the day before, and
     * those still to come are removed. The end date is left as it is.
     */
    private function endFreezesFrom(CarbonImmutable $day): void
    {
        foreach ($this->freezes as $freeze) {
            if (! $freeze->starts_on->isBefore($day)) {
                $freeze->delete();
            } elseif (! $freeze->ends_on->isBefore($day)) {
                $freeze->ends_on = $day->subDay();
                $freeze->save();
            }
        }

        $this->unsetRelation('freezes');
    }

    /**
     * Move the member's memberships queued after this one by the given number of
     * days (later when positive), together with their freezes. When moving later
     * the furthest moves first, and when moving earlier the nearest moves first,
     * so the database never sees two memberships, or two freezes, overlap.
     */
    private function moveQueuedMemberships(int $days): void
    {
        $queuedMemberships = static::query()
            ->where('member_id', $this->member_id)
            ->notCancelled()
            ->where('starts_on', '>', $this->ends_on->toDateString())
            ->orderBy('starts_on', $days > 0 ? 'desc' : 'asc')
            ->with('freezes')
            ->get();

        foreach ($queuedMemberships as $membership) {
            $membership->starts_on = $membership->starts_on->addDays($days);
            $membership->ends_on = $membership->ends_on->addDays($days);
            $membership->save();

            foreach ($membership->freezes->sortBy('starts_on', descending: $days > 0) as $freeze) {
                $freeze->starts_on = $freeze->starts_on->addDays($days);
                $freeze->ends_on = $freeze->ends_on->addDays($days);
                $freeze->save();
            }
        }
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'freeze_days_allowed' => 'integer',
            'visit_limit' => 'integer',
            'unused_minor' => 'integer',
            'list_price' => AsMoney::class.':list_price_minor,currency',
            'price' => AsMoney::class.':price_minor,currency',
            'cancelled_at' => 'immutable_datetime',
            'valid_at_all_branches' => 'boolean',
            'sold_in_app' => 'boolean',
        ];
    }
}

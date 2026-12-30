<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Models;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\PlatformBilling\Events\GymPlanChanged;
use App\Domains\PlatformBilling\Events\GymTrialEnding;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\GymCharge;
use App\Domains\PlatformBilling\PlanMove;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Currency;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\GymSubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * How the platform bills one gym (ADR 0045): its plan and any negotiated
 * prices, how many months each invoice covers, its free trial, the first day
 * of the next period to invoice, and its grace after the due day. A gym
 * without one isn't billed. Changes apply from the next invoice; invoices
 * already issued keep what they were issued with.
 *
 * @property int $platform_plan_id
 * @property int|null $monthly_price_override_minor
 * @property int|null $extra_branch_price_override_minor
 * @property Currency $currency
 * @property int $months_per_invoice
 * @property CarbonImmutable|null $trial_ends_on
 * @property CarbonImmutable|null $trial_reminder_sent_at
 * @property CarbonImmutable $next_period_starts_on
 * @property int $grace_days
 * @property string|null $tin
 * @property-read PlatformPlan $plan
 */
#[UseFactory(GymSubscriptionFactory::class)]
class GymSubscription extends Model
{
    /** @use HasFactory<GymSubscriptionFactory> */
    use BelongsToOrganization, HasFactory;

    /** A new gym's free trial, in days, unless the admin chooses otherwise. */
    public const DEFAULT_TRIAL_DAYS = 30;

    /** How many days before a trial ends its owners are told what they would lose. */
    public const TRIAL_REMINDER_DAYS = 3;

    /** The longest trial, in days. */
    public const MOST_TRIAL_DAYS = 365;

    protected static function booted(): void
    {
        self::saved(fn () => app(Packages::class)->forget());
    }

    /**
     * Start billing a gym: from the day after a free trial of so many days,
     * or, without a trial, from the first billing day given (today at the
     * earliest, where the gym is).
     *
     * @throws BillingRefused when the gym is already billed, the plan is retired or the first day has passed
     */
    public static function start(Organization $gym, SubscriptionTerms $terms, int $trialDays = 0, ?CarbonImmutable $firstBillingDay = null, ?User $admin = null): self
    {
        if (self::of($gym) !== null) {
            throw BillingRefused::alreadyBilled();
        }

        if ($terms->plan->isRetired()) {
            throw BillingRefused::retiredPlan();
        }

        $today = $gym->today();
        $firstBillingDay = $trialDays > 0 ? $today->addDays($trialDays) : ($firstBillingDay ?? $today);

        if ($firstBillingDay->lessThan($today)) {
            throw BillingRefused::firstDayInThePast();
        }

        $subscription = new self;
        $subscription->forceFill([
            'organization_id' => $gym->getKey(),
            'trial_ends_on' => $trialDays > 0 ? $firstBillingDay->subDay() : null,
            'next_period_starts_on' => $firstBillingDay,
        ]);
        $subscription->applyTerms($terms);

        DB::transaction(function () use ($subscription, $gym, $admin): void {
            $subscription->save();
            PlatformLog::record(PlatformAction::BillingSetUp, $admin, $gym, [
                ...$subscription->termsInForce(),
                'trial_ends_on' => $subscription->trial_ends_on,
                'first_billing_day' => $subscription->next_period_starts_on,
            ]);
        });

        return $subscription;
    }

    /**
     * The gym's subscription, or null when it isn't billed.
     */
    public static function of(Organization $gym): ?self
    {
        return self::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->first();
    }

    /**
     * Change the plan, prices, months per invoice, grace or TIN. It applies
     * from the next invoice. A gym may stay on its plan after it is retired,
     * but can't be moved onto a retired one. A request the gym has waiting for
     * the plan is accepted (ADR 0081).
     *
     * @param  bool  $asAsked  the admin is accepting the gym's request
     *
     * @throws BillingRefused when moving onto a retired plan
     */
    public function change(SubscriptionTerms $terms, ?User $admin = null, bool $asAsked = false): void
    {
        if ($terms->plan->isRetired() && $terms->plan->getKey() !== $this->platform_plan_id) {
            throw BillingRefused::retiredPlan();
        }

        DB::transaction(function () use ($terms, $admin, $asAsked): void {
            $gym = Organization::query()->findOrFail($this->organization_id);
            $before = $this->termsInForce();
            $move = $terms->plan->getKey() === $this->platform_plan_id ? null : PlanMove::of($gym, $terms->plan);

            $this->applyTerms($terms)->save();
            $asked = PlanRequest::acceptedBy($this, $admin) || $asAsked;
            $changes = PlatformLog::changes($before, $this->termsInForce());

            if ($asked || $changes !== []) {
                PlatformLog::record(
                    $asked ? PlatformAction::PlanRequestAccepted : PlatformAction::BillingChanged,
                    $admin,
                    $gym,
                    ['plan' => $this->plan->name, ...$changes],
                );
            }

            if ($move !== null) {
                GymPlanChanged::dispatch($this, $move);
            }
        });
    }

    /**
     * Tell a gym's owners, a few days before its trial ends, what its plan
     * lacks of what the trial has, or that they have more than it allows. It
     * is said once a trial, and not at all when nothing is lost (ADR 0081).
     * Its extras stay (ADR 0083).
     */
    public static function remindOfTrialEnd(Organization $gym): bool
    {
        $subscription = self::of($gym);
        $today = $gym->today();

        if ($subscription === null
            || $subscription->trial_ends_on === null
            || $subscription->trial_reminder_sent_at !== null
            || ! $subscription->isOnTrial($today)
            || $today->lessThan($subscription->trial_ends_on->subDays(self::TRIAL_REMINDER_DAYS))) {
            return false;
        }

        $plan = $subscription->plan;
        $afterIt = $subscription->trial_ends_on->addDay();
        $extras = array_filter(GymExtra::runningAt($gym), fn (GymExtra $extra): bool => $extra->isRunningOn($afterIt));
        $lacks = array_values(array_filter(Feature::cases(), fn (Feature $feature): bool => ! in_array($feature, $plan->features(), true)
            && ! array_any($extras, fn (GymExtra $extra): bool => $extra->feature === $feature)));
        $over = [];

        foreach (Limit::cases() as $limit) {
            // Its SMS were limited during the trial too.
            $most = $limit->isMonthly() ? null : $plan->limitOf($limit);
            $most = $most === null ? null : $most + array_sum(array_map(fn (GymExtra $extra): int => $extra->limit === $limit ? (int) $extra->how_many : 0, $extras));
            $now = $most === null ? 0 : app(Packages::class)->countOf($limit, $gym);

            if ($most !== null && $now > $most) {
                $over[$limit->value] = ['now' => $now, 'most' => $most];
            }
        }

        if ($lacks === [] && $over === []) {
            return false;
        }

        $claimed = self::query()->acrossOrganizations()
            ->whereKey($subscription->getKey())
            ->whereNull('trial_reminder_sent_at')
            ->update(['trial_reminder_sent_at' => CarbonImmutable::now()]);

        if ($claimed !== 1) {
            return false;
        }

        GymTrialEnding::dispatch($subscription, $lacks, $over);

        return true;
    }

    /**
     * Give the gym a longer trial, to the given day; billing starts the day after.
     *
     * @throws BillingRefused when the trial has ended or the day isn't later than its end
     */
    public function extendTrial(Organization $gym, CarbonImmutable $until, ?User $admin = null): void
    {
        if (! $this->isOnTrial($gym->today()) || $this->trial_ends_on === null) {
            throw BillingRefused::notOnTrial();
        }

        if (! $until->greaterThan($this->trial_ends_on)) {
            throw BillingRefused::trialNotLonger();
        }

        $firstInvoiceIssued = GymInvoice::query()->acrossOrganizations()
            ->where('organization_id', $this->organization_id)
            ->whereNull('voided_at')
            ->where('period_starts_on', '>', $this->trial_ends_on)
            ->exists();

        if ($firstInvoiceIssued) {
            throw BillingRefused::firstInvoiceIssued();
        }

        DB::transaction(function () use ($gym, $until, $admin): void {
            PlatformLog::record(PlatformAction::TrialExtended, $admin, $gym, ['until' => $until, 'until_was' => $this->trial_ends_on]);
            $this->forceFill(['trial_ends_on' => $until, 'next_period_starts_on' => $until->addDay(), 'trial_reminder_sent_at' => null])->save();
        });
    }

    public function isOnTrial(CarbonImmutable $today): bool
    {
        return $this->trial_ends_on !== null && $today->lessThanOrEqualTo($this->trial_ends_on);
    }

    /** @return BelongsTo<PlatformPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(PlatformPlan::class, 'platform_plan_id');
    }

    /**
     * The monthly price for the first branch: the negotiated one, or the plan's.
     */
    public function monthlyPrice(): Money
    {
        return $this->monthly_price_override_minor === null
            ? $this->plan->monthly_price
            : Money::ofMinor($this->monthly_price_override_minor, $this->currency);
    }

    /**
     * The monthly price for each extra branch: the negotiated one, or the plan's.
     */
    public function extraBranchPrice(): Money
    {
        return $this->extra_branch_price_override_minor === null
            ? $this->plan->extra_branch_price
            : Money::ofMinor($this->extra_branch_price_override_minor, $this->currency);
    }

    public function hasNegotiatedPrices(): bool
    {
        return $this->monthly_price_override_minor !== null || $this->extra_branch_price_override_minor !== null;
    }

    /**
     * What the gym's next invoice comes to with this many branches and these
     * extras.
     *
     * @param  list<GymInvoiceExtra>  $extras
     */
    public function charge(int $branches, array $extras = []): GymCharge
    {
        return new GymCharge(
            $this->monthlyPrice(),
            $this->extraBranchPrice(),
            max(1, $branches),
            $this->months_per_invoice,
            $this->plan->discountFor($this->months_per_invoice),
            GymInvoiceExtra::totalOf($extras),
        );
    }

    /**
     * What the gym's next invoice comes to with the branches and extras it has now.
     */
    public function chargeNow(): GymCharge
    {
        return $this->charge(
            Branch::query()->acrossOrganizations()->where('organization_id', $this->organization_id)->count(),
            $this->nextExtras(),
        );
    }

    /**
     * The extras the gym's next invoice charges for (ADR 0083), as they are now.
     *
     * @return list<GymInvoiceExtra>
     */
    public function nextExtras(): array
    {
        $gym = Organization::query()->findOrFail($this->organization_id);

        return GymInvoiceExtra::linesFor($gym, $this->plan, $this->next_period_starts_on->max($gym->today()), $this->months_per_invoice);
    }

    /**
     * The plan and terms, for the admin log.
     *
     * @return array<string, Money|string|int|null>
     */
    private function termsInForce(): array
    {
        return [
            'plan' => $this->plan->name,
            'monthly_price' => $this->monthlyPrice(),
            'extra_branch_price' => $this->extraBranchPrice(),
            'months_per_invoice' => $this->months_per_invoice,
            'grace_days' => $this->grace_days,
            'tin' => $this->tin,
        ];
    }

    private function applyTerms(SubscriptionTerms $terms): self
    {
        return $this->forceFill([
            'platform_plan_id' => $terms->plan->getKey(),
            'monthly_price_override_minor' => $terms->monthlyPriceOverride?->minor,
            'extra_branch_price_override_minor' => $terms->extraBranchPriceOverride?->minor,
            'currency' => $terms->plan->monthly_price->currency,
            'months_per_invoice' => $terms->monthsPerInvoice,
            'grace_days' => $terms->graceDays,
            'tin' => blank($terms->tin) ? null : trim((string) $terms->tin),
        ])->setRelation('plan', $terms->plan);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'platform_plan_id' => 'integer',
            'monthly_price_override_minor' => 'integer',
            'extra_branch_price_override_minor' => 'integer',
            'currency' => Currency::class,
            'months_per_invoice' => 'integer',
            'trial_ends_on' => 'immutable_date',
            'trial_reminder_sent_at' => 'immutable_datetime',
            'next_period_starts_on' => 'immutable_date',
            'grace_days' => 'integer',
        ];
    }
}

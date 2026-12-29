<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\PlatformBilling\Events\GymExtraEnding;
use App\Domains\PlatformBilling\Events\GymExtraGiven;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\NamesAnExtra;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * Something the platform gives one gym on top of its plan (ADR 0083): a
 * feature the plan lacks, or so many more members, branches or staff. It
 * opens at once and lasts until its last day, or until it is ended when it
 * has none. When it ends, what is open is finished as when a plan loses a
 * feature (ADR 0081). Changed only through give(), extend() and end().
 *
 * @property int $id
 * @property int $organization_id
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on its last day, or null for no end
 * @property Money $monthly_price Stored in monthly_price_minor and currency; zero when it is free.
 * @property string $reason
 * @property int|null $given_by_user_id
 * @property CarbonImmutable|null $ending_reminder_sent_at
 * @property-read User|null $givenBy
 */
class GymExtra extends Model
{
    use BelongsToOrganization, NamesAnExtra;

    /** How many days before it ends its gym's owners are told. */
    public const REMINDER_DAYS = 3;

    protected static function booted(): void
    {
        self::saved(fn () => app(Packages::class)->forget());
    }

    /**
     * Give the gym an extra from today.
     *
     * @throws BillingRefused when the gym has it anyway, isn't billed or is closed, or the last day has passed
     */
    public static function give(Organization $gym, ExtraTerms $terms, string $reason, ?User $by): self
    {
        if (trim($reason) === '') {
            throw BillingRefused::noExtraReason();
        }

        return DB::transaction(function () use ($gym, $terms, $reason, $by): self {
            $subscription = GymSubscription::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->lockForUpdate()->first();
            $today = $gym->today();

            if ($subscription === null || $gym->refresh()->isClosed()) {
                throw BillingRefused::extraForAGymNotBilled();
            }

            if ($terms->endsOn !== null && $terms->endsOn->lessThan($today)) {
                throw BillingRefused::extraEndsInThePast();
            }

            if ($terms->feature !== null && in_array($terms->feature, $subscription->plan->features(), true)
                || $terms->limit !== null && $subscription->plan->limitOf($terms->limit) === null) {
                throw BillingRefused::extraInThePlan();
            }

            if ($terms->feature !== null && self::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->where('feature', $terms->feature)->runningOn($today)->exists()) {
                throw BillingRefused::extraGivenAlready();
            }

            $extra = new self;
            $extra->forceFill([
                'organization_id' => $gym->getKey(),
                'feature' => $terms->feature,
                'limit' => $terms->limit,
                'how_many' => $terms->howMany,
                'starts_on' => $today,
                'ends_on' => $terms->endsOn,
                'monthly_price' => $terms->monthlyPrice,
                'reason' => trim($reason),
                'given_by_user_id' => $by?->getKey(),
            ])->save();

            PlatformLog::record(PlatformAction::ExtraGiven, $by, $gym, [
                ...$extra->forTheLog(),
                'ends_on' => $terms->endsOn,
                'monthly_price' => $terms->monthlyPrice->isZero() ? null : $terms->monthlyPrice,
                'reason' => trim($reason),
            ]);
            GymExtraGiven::dispatch($extra);

            return $extra;
        });
    }

    /**
     * Let it last longer: until a later day, or with no end.
     *
     * @throws BillingRefused when it has ended or the day isn't later
     */
    public function extend(?CarbonImmutable $until, ?User $by): void
    {
        $this->changeWhileRunning(function (Organization $gym) use ($until, $by): void {
            if ($this->ends_on === null || ($until !== null && ! $until->greaterThan($this->ends_on))) {
                throw BillingRefused::extraNotLonger();
            }

            PlatformLog::record(PlatformAction::ExtraExtended, $by, $gym, [...$this->forTheLog(), 'ends_on' => $until, 'ends_on_was' => $this->ends_on]);
            $this->forceFill(['ends_on' => $until, 'ending_reminder_sent_at' => null])->save();
        });
    }

    /**
     * End it now rather than on its last day, and tell the gym's owners. One
     * already invoiced lasts to the end of the time it was invoiced for.
     *
     * @throws BillingRefused when it has ended, already ends then, or no reason is given
     */
    public function end(string $reason, ?User $by): void
    {
        if (trim($reason) === '') {
            throw BillingRefused::noExtraReason();
        }

        $this->changeWhileRunning(function (Organization $gym) use ($reason, $by): void {
            $lastDay = $this->lastDayIfEndedNow($gym->today());

            if ($this->ends_on !== null && $lastDay->equalTo($this->ends_on)) {
                throw BillingRefused::extraInvoicedToItsEnd();
            }

            PlatformLog::record(PlatformAction::ExtraEnded, $by, $gym, [...$this->forTheLog(), 'ends_on' => $lastDay, 'ends_on_was' => $this->ends_on, 'reason' => trim($reason)]);
            $this->forceFill(['ends_on' => $lastDay, 'ending_reminder_sent_at' => CarbonImmutable::now()])->save();
            GymExtraEnding::dispatch($this);
        });
    }

    /**
     * The last day it would have when ended today: yesterday, or the last one
     * its gym was invoiced for, though never after the one it has.
     */
    public function lastDayIfEndedNow(CarbonImmutable $today): CarbonImmutable
    {
        $invoicedUntil = GymInvoiceExtra::query()->acrossOrganizations()
            ->where('gym_extra_id', $this->getKey())
            ->whereIn('gym_invoice_id', GymInvoice::query()->acrossOrganizations()->where('organization_id', $this->organization_id)->whereNull('voided_at')->select('id'))
            ->max('paid_until');
        $yesterday = $today->subDay();

        if ($invoicedUntil === null) {
            return $yesterday;
        }

        $lastDay = CarbonImmutable::parse((string) $invoicedUntil, $today->timezone);

        return $yesterday->max($this->ends_on === null ? $lastDay : $lastDay->min($this->ends_on));
    }

    /**
     * Tell a gym's owners, a few days ahead, of each extra about to end, once.
     * Nothing is said of a feature their plan has by now, nor of one given
     * for so short a time that they were only just told.
     *
     * @return int how many were announced
     */
    public static function remindOfEnds(Organization $gym): int
    {
        $today = $gym->today();
        $plan = GymSubscription::of($gym)?->plan;
        $reminded = 0;

        $ending = self::query()->acrossOrganizations()
            ->where('organization_id', $gym->getKey())
            ->whereNull('ending_reminder_sent_at')
            ->whereBetween('ends_on', [$today->toDateString(), $today->addDays(self::REMINDER_DAYS)->toDateString()])
            ->orderBy('id')
            ->get();

        foreach ($ending as $extra) {
            if ($extra->ends_on === null || $extra->starts_on->diffInDays($extra->ends_on) <= self::REMINDER_DAYS || $plan === null || $extra->isInPlan($plan)) {
                continue;
            }

            $claimed = self::query()->acrossOrganizations()->whereKey($extra->getKey())->whereNull('ending_reminder_sent_at')
                ->update(['ending_reminder_sent_at' => CarbonImmutable::now()]);

            if ($claimed === 1) {
                GymExtraEnding::dispatch($extra);
                $reminded++;
            }
        }

        return $reminded;
    }

    /**
     * The gym's extras running today, in the order they were given.
     *
     * @return list<self>
     */
    public static function runningAt(Organization $gym): array
    {
        return array_values(self::query()->acrossOrganizations()
            ->where('organization_id', $gym->getKey())
            ->runningOn($gym->today())
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * Whether the plan gives it anyway, so it changes nothing.
     */
    public function isInPlan(PlatformPlan $plan): bool
    {
        return $this->feature !== null
            ? in_array($this->feature, $plan->features(), true)
            : $this->limit !== null && $plan->limitOf($this->limit) === null;
    }

    public function isRunningOn(CarbonImmutable $day): bool
    {
        return $this->starts_on->lessThanOrEqualTo($day) && ($this->ends_on === null || $this->ends_on->greaterThanOrEqualTo($day));
    }

    public function isFree(): bool
    {
        return $this->monthly_price->isZero();
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function runningOn(Builder $query, CarbonImmutable $day): void
    {
        $query->where('starts_on', '<=', $day->toDateString())
            ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $day->toDateString()));
    }

    /** @return BelongsTo<User, $this> */
    public function givenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'given_by_user_id');
    }

    /**
     * The gym's subscription is locked first, as when an invoice is issued,
     * so an extra isn't ended while it is being charged.
     *
     * @param  callable(Organization): void  $change
     */
    private function changeWhileRunning(callable $change): void
    {
        DB::transaction(function () use ($change): void {
            GymSubscription::query()->acrossOrganizations()->where('organization_id', $this->organization_id)->lockForUpdate()->first();
            $this->setRawAttributes(self::query()->acrossOrganizations()->lockForUpdate()->findOrFail($this->getKey())->getAttributes(), true);
            $gym = Organization::query()->findOrFail($this->organization_id);

            if (! $this->isRunningOn($gym->today())) {
                throw BillingRefused::extraEnded();
            }

            $change($gym);
        });
    }

    /**
     * @return array<string, string|int>
     */
    private function forTheLog(): array
    {
        return $this->limit === null
            ? ['feature' => (string) $this->feature?->value]
            : ['limit' => $this->limit->value, 'how_many' => (int) $this->how_many];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'feature' => Feature::class,
            'limit' => Limit::class,
            'how_many' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'monthly_price' => AsMoney::class.':monthly_price_minor,currency',
            'given_by_user_id' => 'integer',
            'ending_reminder_sent_at' => 'immutable_datetime',
        ];
    }
}

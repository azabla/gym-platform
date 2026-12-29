<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\GymCharge;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PlatformPlanFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * What the platform charges a gym each month, such as "Standard: 2,000 ETB,
 * and 500 ETB for each extra branch". Prices include VAT. Paying 3, 6 or 12
 * months at once may earn a discount. Plans belong to the platform, not to a
 * gym. Retiring a plan keeps the gyms already on it, but it isn't offered for
 * new ones. See ADR 0045.
 *
 * A plan also says which features its gyms have and the most members,
 * branches and staff (ADR 0081). A new one has every feature and no limits.
 *
 * @property string $name
 * @property Money $monthly_price Stored in monthly_price_minor and currency.
 * @property Money $extra_branch_price Stored in extra_branch_price_minor and currency.
 * @property int $discount_3_months
 * @property int $discount_6_months
 * @property int $discount_12_months
 * @property list<string> $features Read them with features().
 * @property int|null $most_members
 * @property int|null $most_branches
 * @property int|null $most_staff
 * @property int|null $most_sms Read it with limitOf(), which knows when the next one starts.
 * @property int|null $most_sms_next
 * @property CarbonImmutable|null $most_sms_next_from
 * @property CarbonImmutable|null $retired_at
 */
#[Fillable(['name', 'monthly_price', 'extra_branch_price', 'discount_3_months', 'discount_6_months', 'discount_12_months'])]
#[UseFactory(PlatformPlanFactory::class)]
class PlatformPlan extends Model
{
    /** @use HasFactory<PlatformPlanFactory> */
    use HasFactory;

    /** Whose 1st of the month a lower number of SMS starts on. */
    private const TIMEZONE = 'Africa/Addis_Ababa';

    /**
     * The same defaults as the database columns.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'discount_3_months' => 0,
        'discount_6_months' => 0,
        'discount_12_months' => 0,
    ];

    protected static function booted(): void
    {
        self::creating(function (self $plan): void {
            if (! array_key_exists('features', $plan->getAttributes())) {
                $plan->setToInclude(Feature::cases());
            }
        });
        self::saved(fn () => app(Packages::class)->forget());
    }

    /**
     * Plans offered for new gyms: those not retired.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function offered(Builder $query): void
    {
        $query->whereNull('retired_at');
    }

    /**
     * The discount, in percent, for an invoice covering this many months.
     */
    public function discountFor(int $months): int
    {
        return match ($months) {
            3 => $this->discount_3_months,
            6 => $this->discount_6_months,
            12 => $this->discount_12_months,
            default => 0,
        };
    }

    /**
     * What a gym with this many branches pays for this many months.
     */
    public function charges(int $branches, int $months): GymCharge
    {
        return new GymCharge($this->monthly_price, $this->extra_branch_price, $branches, $months, $this->discountFor($months));
    }

    /**
     * The features gyms on the plan have.
     *
     * @return list<Feature>
     */
    public function features(): array
    {
        return Feature::listOf($this->features);
    }

    /**
     * The most of it a gym on the plan may have, or null for no limit.
     */
    public function limitOf(Limit $limit): ?int
    {
        return match ($limit) {
            Limit::Members => $this->most_members,
            Limit::Branches => $this->most_branches,
            Limit::Staff => $this->most_staff,
            Limit::Sms => $this->nextSmsLimitHasStarted() ? $this->most_sms_next : $this->most_sms,
        };
    }

    /**
     * The lower number of SMS a month that waits for the 1st, if any.
     *
     * @return array{most: int, from: CarbonImmutable}|null
     */
    public function nextSmsLimit(): ?array
    {
        return $this->most_sms_next === null || $this->most_sms_next_from === null || $this->nextSmsLimitHasStarted()
            ? null
            : ['most' => $this->most_sms_next, 'from' => $this->most_sms_next_from];
    }

    private function nextSmsLimitHasStarted(): bool
    {
        return $this->most_sms_next_from !== null && $this->most_sms_next_from->toDateString() <= self::today()->toDateString();
    }

    private static function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now(self::TIMEZONE)->toDateString());
    }

    /**
     * A new plan to offer gyms.
     *
     * @param  array<string, mixed>  $details  name, prices and discounts
     * @param  list<Feature>  $features
     * @param  array<string, int|null>  $limits  by Limit value; null for no limit
     */
    public static function add(array $details, array $features, array $limits, User $by): self
    {
        return DB::transaction(function () use ($details, $features, $limits, $by): self {
            $plan = (new self($details))->setToInclude($features, $limits);
            $plan->save();
            PlatformLog::record(PlatformAction::PlanAdded, $by, details: ['plan' => $plan->name, 'monthly_price' => $plan->monthly_price]);

            return $plan;
        });
    }

    /**
     * Change the plan's name, prices and discounts, and what it includes. A
     * plan with gyms on it can be given more, never less, so none of them
     * loses something without being told: retire it and add a smaller one
     * instead (ADR 0081). SMS may be fewer, as each costs the platform, but
     * only from the 1st of the next month (ADR 0084).
     *
     * @param  array<string, mixed>  $details  name, prices and discounts
     * @param  list<Feature>  $features
     * @param  array<string, int|null>  $limits  by Limit value; null for no limit
     *
     * @throws BillingRefused when gyms on it would lose something
     */
    public function change(array $details, array $features, array $limits, ?User $by = null): void
    {
        DB::transaction(function () use ($details, $features, $limits, $by): void {
            self::query()->lockForUpdate()->findOrFail($this->getKey());

            $lost = $this->whatWouldBeLost($features, $limits);
            $gyms = $this->gymsOnIt();

            if ($gyms > 0 && $lost !== []) {
                throw BillingRefused::gymsWouldLose($gyms, $lost);
            }

            $before = $this->forTheLog();
            $had = $this->features();
            $sms = $gyms > 0 ? $this->smsFromNowAndNext($limits[Limit::Sms->value] ?? null) : [];
            $this->fill($details)->setToInclude($features, $limits)->forceFill($sms)->save();
            $changes = [
                ...PlatformLog::changes($before, $this->forTheLog()),
                ...array_filter([
                    'added' => self::named($this->features(), except: $had),
                    'taken_away' => self::named($had, except: $this->features()),
                ]),
            ];

            if ($changes !== []) {
                PlatformLog::record(PlatformAction::PlanEdited, $by, details: ['plan' => $this->name, ...$changes]);
            }
        });
    }

    /**
     * Set what the plan includes, without saving it.
     *
     * @param  list<Feature>  $features
     * @param  array<string, int|null>  $limits  by Limit value; null for no limit
     */
    public function setToInclude(array $features, array $limits = []): self
    {
        return $this->forceFill([
            'features' => array_map(fn (Feature $feature): string => $feature->value, Feature::listOf($features)),
            'most_members' => $limits[Limit::Members->value] ?? null,
            'most_branches' => $limits[Limit::Branches->value] ?? null,
            'most_staff' => $limits[Limit::Staff->value] ?? null,
            'most_sms' => $limits[Limit::Sms->value] ?? null,
            'most_sms_next' => null,
            'most_sms_next_from' => null,
        ]);
    }

    /**
     * The number of SMS a month for a plan with gyms on it: more at once,
     * fewer from the 1st of the next month.
     *
     * @return array<string, int|string|null>
     */
    private function smsFromNowAndNext(?int $most): array
    {
        $now = $this->limitOf(Limit::Sms);

        if ($most === null || ($now !== null && $most >= $now)) {
            return ['most_sms' => $most, 'most_sms_next' => null, 'most_sms_next_from' => null];
        }

        return ['most_sms' => $now, 'most_sms_next' => $most, 'most_sms_next_from' => self::today()->startOfMonth()->addMonth()->toDateString()];
    }

    /**
     * What a gym on the plan has now and wouldn't any more, in words.
     *
     * @param  list<Feature>  $features
     * @param  array<string, int|null>  $limits
     * @return list<string>
     */
    private function whatWouldBeLost(array $features, array $limits): array
    {
        $lost = [];

        foreach ($this->features() as $feature) {
            if (! in_array($feature, $features, true)) {
                $lost[] = $feature->label();
            }
        }

        foreach (Limit::cases() as $limit) {
            $now = $this->limitOf($limit);
            $then = $limits[$limit->value] ?? null;

            if (! $limit->isMonthly() && $then !== null && ($now === null || $then < $now)) {
                $lost[] = $limit->label();
            }
        }

        return $lost;
    }

    /**
     * How many gyms have what the plan includes: those on it, and those that
     * left it but were invoiced on it for a time that hasn't ended.
     */
    public function gymsOnIt(): int
    {
        $invoiced = GymInvoice::query()->acrossOrganizations()
            ->where('platform_plan_id', $this->getKey())
            ->whereNull('voided_at')
            // A day back, for gyms whose today is behind the platform's.
            ->where('period_ends_on', '>=', CarbonImmutable::now()->subDay()->toDateString());

        return GymSubscription::query()->acrossOrganizations()
            ->where(fn (Builder $subscriptions) => $subscriptions
                ->where('platform_plan_id', $this->getKey())
                ->orWhereIn('organization_id', $invoiced->select('organization_id')))
            ->count();
    }

    public function retire(?User $by = null): void
    {
        DB::transaction(function () use ($by): void {
            $this->forceFill(['retired_at' => CarbonImmutable::now()])->save();
            PlatformLog::record(PlatformAction::PlanRetired, $by, details: ['plan' => $this->name]);
        });
    }

    public function offerAgain(?User $by = null): void
    {
        DB::transaction(function () use ($by): void {
            $this->forceFill(['retired_at' => null])->save();
            PlatformLog::record(PlatformAction::PlanOfferedAgain, $by, details: ['plan' => $this->name]);
        });
    }

    /**
     * What an admin may change besides its features, for the admin log.
     *
     * @return array<string, Money|string|int|null>
     */
    private function forTheLog(): array
    {
        return [
            'name' => $this->name,
            'monthly_price' => $this->monthly_price,
            'extra_branch_price' => $this->extra_branch_price,
            'discount_3_months' => $this->discount_3_months,
            'discount_6_months' => $this->discount_6_months,
            'discount_12_months' => $this->discount_12_months,
            'most_members' => $this->most_members,
            'most_branches' => $this->most_branches,
            'most_staff' => $this->most_staff,
            'most_sms' => $this->nextSmsLimit()['most'] ?? $this->limitOf(Limit::Sms),
        ];
    }

    /**
     * @param  list<Feature>  $features
     * @param  list<Feature>  $except
     */
    private static function named(array $features, array $except): string
    {
        $labels = [];

        foreach ($features as $feature) {
            if (! in_array($feature, $except, true)) {
                $labels[] = $feature->label();
            }
        }

        return implode(', ', $labels);
    }

    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'monthly_price' => AsMoney::class.':monthly_price_minor,currency',
            'extra_branch_price' => AsMoney::class.':extra_branch_price_minor,currency',
            'discount_3_months' => 'integer',
            'discount_6_months' => 'integer',
            'discount_12_months' => 'integer',
            'features' => 'array',
            'most_members' => 'integer',
            'most_branches' => 'integer',
            'most_staff' => 'integer',
            'most_sms' => 'integer',
            'most_sms_next' => 'integer',
            'most_sms_next_from' => 'immutable_date',
            'retired_at' => 'immutable_datetime',
        ];
    }
}

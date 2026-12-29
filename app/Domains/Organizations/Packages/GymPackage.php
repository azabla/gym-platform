<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages;

use Carbon\CarbonImmutable;

/**
 * What a gym has today (ADR 0081): the features of its platform plan and the
 * most members, branches and staff it may have. A gym on its free trial, or
 * one the platform doesn't bill, has everything; only
 * its plan's SMS a month count during a trial (ADR 0084). One that moved to a smaller
 * plan keeps what it paid for until that time ends.
 */
final readonly class GymPackage
{
    /**
     * @param  string|null  $planName  null when the gym isn't billed
     * @param  list<Feature>  $features
     * @param  array<string, int>  $limits  by Limit value; one that isn't there has no limit
     * @param  array<string, CarbonImmutable>  $endsOn  the last day of each feature it has now but its plan doesn't, by Feature value
     * @param  CarbonImmutable|null  $trialEndsOn  while it is on its free trial
     * @param  list<Feature>  $hidden  what it would have, but its owners switched off (ADR 0082)
     */
    public function __construct(
        public ?string $planName,
        public array $features,
        public array $limits = [],
        public array $endsOn = [],
        public ?CarbonImmutable $trialEndsOn = null,
        public array $hidden = [],
    ) {}

    /**
     * A gym that isn't billed: everything, without limits.
     */
    public static function everything(): self
    {
        return new self(null, Feature::cases());
    }

    /**
     * The same without what the gym's owners switched off (ADR 0082).
     *
     * @param  list<Feature>  $hidden
     */
    public function without(array $hidden): self
    {
        return new self(
            $this->planName,
            array_values(array_filter($this->features, fn (Feature $feature): bool => ! in_array($feature, $hidden, true))),
            $this->limits,
            $this->endsOn,
            $this->trialEndsOn,
            array_values(array_filter($this->features, fn (Feature $feature): bool => in_array($feature, $hidden, true))),
        );
    }

    public function includes(Feature $feature): bool
    {
        return in_array($feature, $this->features, true);
    }

    /**
     * The most of it the gym may have, or null for no limit.
     */
    public function limitOf(Limit $limit): ?int
    {
        return $this->limits[$limit->value] ?? null;
    }

    /**
     * The last day the gym has the feature, when its plan doesn't include it.
     */
    public function endOf(Feature $feature): ?CarbonImmutable
    {
        return $this->endsOn[$feature->value] ?? null;
    }
}

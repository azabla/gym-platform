<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Packages;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Scoped;

/**
 * What the current gym may use (ADR 0081). Ask it before starting anything
 * in a feature a plan may leave out, and before adding a member, a branch or
 * a staff member. A feature the plan doesn't include is finished, not cut
 * off: what is there can still be seen, used up, paid and cancelled.
 *
 * Remembered for the request or job, by gym and its today.
 */
#[Scoped]
final class Packages
{
    /** @var array<string, GymPackage> */
    private array $packages = [];

    /** @var array<string, bool> */
    private array $records = [];

    public function __construct(
        private readonly CurrentOrganization $currentOrganization,
        private readonly IncludedInPlan $includedInPlan,
        private readonly GymUse $use,
    ) {}

    /**
     * What the gym has today; the current gym's when none is given.
     */
    public function of(?Organization $gym = null): GymPackage
    {
        $gym ??= $this->currentOrganization->get();

        return $this->packages[$gym->getKey().' '.$gym->today()->toDateString()] ??= $this->includedInPlan->packageOf($gym);
    }

    public function includes(Feature $feature, ?Organization $gym = null): bool
    {
        return $this->of($gym)->includes($feature);
    }

    /**
     * Whether the gym's plan doesn't include the feature but it still has
     * records of it to see and finish.
     */
    public function isFinishing(Feature $feature, ?Organization $gym = null): bool
    {
        if ($this->includes($feature, $gym)) {
            return false;
        }

        $gym ??= $this->currentOrganization->get();

        return $this->records[$gym->getKey().' '.$feature->value] ??= $this->use->hasRecordsOf($feature, $gym);
    }

    /**
     * Whether staff see the feature at all.
     */
    public function shows(Feature $feature, ?Organization $gym = null): bool
    {
        return $this->includes($feature, $gym) || $this->isFinishing($feature, $gym);
    }

    /**
     * @throws NotInPackage when the current gym's plan doesn't include it
     */
    public function require(Feature $feature): void
    {
        if (! $this->includes($feature)) {
            throw NotInPackage::feature($feature);
        }
    }

    /**
     * The same for the members app, whose members don't deal with the platform.
     *
     * @throws NotInPackage
     */
    public function requireForMembers(Feature $feature): void
    {
        if (! $this->includes($feature)) {
            throw NotInPackage::forMembers();
        }
    }

    /**
     * For what only shows the feature, such as its reports.
     *
     * @throws NotInPackage when the current gym has nothing of it to see either
     */
    public function requireToShow(Feature $feature): void
    {
        if (! $this->shows($feature)) {
            throw NotInPackage::feature($feature);
        }
    }

    /**
     * The last day the gym had a feature it doesn't have now, or null.
     */
    public function lastDayOf(Feature $feature, ?Organization $gym = null): ?CarbonImmutable
    {
        return $this->includes($feature, $gym) ? null : $this->includedInPlan->lastDayOf($feature, $gym ?? $this->currentOrganization->get());
    }

    /**
     * The last day the gym would have a feature it has now, if its plan no
     * longer included it: its trial's last, or that of the time it was
     * invoiced for. One that has passed means at once.
     */
    public function lastDayIfPlanWereWithout(Feature $feature, Organization $gym): ?CarbonImmutable
    {
        return $this->includedInPlan->lastDayOf($feature, $gym);
    }

    /**
     * How many more the gym may add, or null when there is no limit.
     */
    public function roomFor(Limit $limit, ?Organization $gym = null): ?int
    {
        $most = $this->of($gym)->limitOf($limit);

        return $most === null ? null : max(0, $most - $this->use->countOf($limit, $gym ?? $this->currentOrganization->get()));
    }

    /**
     * How many of it the gym has now.
     */
    public function countOf(Limit $limit, ?Organization $gym = null): int
    {
        return $this->use->countOf($limit, $gym ?? $this->currentOrganization->get());
    }

    /**
     * Before adding one more of what the gym's plan may limit. Members who
     * renew are never refused, so a gym can go over its number of members.
     *
     * @throws NotInPackage when the current gym has no room for it
     */
    public function requireRoomFor(Limit $limit): void
    {
        $refusal = $this->refusalToAdd($limit);

        if ($refusal !== null) {
            throw $refusal;
        }
    }

    /**
     * Why the current gym can't add so many more, or null when it can.
     */
    public function refusalToAdd(Limit $limit, int $howMany = 1): ?NotInPackage
    {
        $room = $this->roomFor($limit);

        return $room === null || $room >= $howMany ? null : NotInPackage::limit($limit, (int) $this->of()->limitOf($limit), $room);
    }

    /**
     * Forget what is remembered, once a plan, a gym's terms or its invoices change.
     */
    public function forget(): void
    {
        $this->packages = [];
        $this->records = [];
    }
}

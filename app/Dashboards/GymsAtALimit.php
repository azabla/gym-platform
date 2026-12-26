<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\PackageOfSubscription;

/**
 * The gyms with as many members, branches or staff as their platform plan
 * allows, or more (ADR 0081): those to offer a bigger plan. Members who
 * renew are never refused, so a gym can be over.
 *
 * @phpstan-import-type Figures from GymFigures
 */
final readonly class GymsAtALimit
{
    public function __construct(private PackageOfSubscription $packages, private GymFigures $figures) {}

    /**
     * Each limit the gyms are at or over, such as "Members 312 of 300", by
     * gym id, for those at any.
     *
     * @param  iterable<Organization>  $gyms
     * @param  array<int, Figures>  $figures  the same gyms'
     * @return array<int, list<string>>
     */
    public function among(iterable $gyms, array $figures): array
    {
        $reached = [];

        foreach ($this->packages->packagesOf($gyms) as $id => $package) {
            foreach (Limit::cases() as $limit) {
                $most = $package->limitOf($limit);
                $now = match ($limit) {
                    Limit::Members => $figures[$id]['valid_memberships'],
                    Limit::Branches => $figures[$id]['branches'],
                    Limit::Staff => $figures[$id]['staff'],
                };

                if ($most !== null && $now >= $most) {
                    $reached[$id][] = sprintf('%s %s of %s', $limit->shortLabel(), number_format($now), number_format($most));
                }
            }
        }

        return $reached;
    }

    /**
     * The ids of every open gym at or over a limit.
     *
     * @return list<int>
     */
    public function ids(): array
    {
        $gyms = Organization::query()->whereNull('closed_at')->get();

        return array_keys($this->among($gyms, $this->figures->of($gyms)));
    }
}

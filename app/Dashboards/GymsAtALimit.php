<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\PackageOfSubscription;
use App\Notifications\GymSmsAllowance;

/**
 * The gyms with as many members, branches, staff or SMS as their platform plan
 * allows with its extras, or more (ADR 0081), or near it (ADR 0083): those
 * to offer a bigger plan. Members who renew are never refused, so a gym can
 * be over.
 *
 * @phpstan-import-type Figures from GymFigures
 */
final readonly class GymsAtALimit
{
    /** From how much of a limit a gym is near it, in percent. */
    public const NEAR = 80;

    public function __construct(private PackageOfSubscription $packages, private GymFigures $figures) {}

    /**
     * Each limit the gyms have reached this much of, such as "Members 312 of 300", by
     * gym id, for those at any.
     *
     * @param  iterable<Organization>  $gyms
     * @param  array<int, Figures>  $figures  the same gyms'
     * @return array<int, list<string>>
     */
    public function among(iterable $gyms, array $figures, int $percent = 100): array
    {
        $reached = [];
        $gyms = collect($gyms);
        $sms = GymSmsCounts::of($gyms->mapWithKeys(fn (Organization $gym): array => [(int) $gym->getKey() => GymSmsAllowance::monthOf($gym)])->all());

        foreach ($this->packages->packagesOf($gyms) as $id => $package) {
            foreach (Limit::cases() as $limit) {
                $most = $package->limitOf($limit);
                $now = match ($limit) {
                    Limit::Members => $figures[$id]['valid_memberships'],
                    Limit::Branches => $figures[$id]['branches'],
                    Limit::Staff => $figures[$id]['staff'],
                    Limit::Sms => $sms[$id]['sent'],
                };

                if ($most !== null && $now * 100 >= $most * $percent) {
                    $reached[$id][] = sprintf('%s %s of %s', $limit->shortLabel(), number_format($now), number_format($most));
                }
            }
        }

        return $reached;
    }

    /**
     * The ids of every open gym that has reached this much of a limit.
     *
     * @return list<int>
     */
    public function ids(int $percent = 100): array
    {
        $gyms = Organization::query()->whereNull('closed_at')->get();

        return array_keys($this->among($gyms, $this->figures->of($gyms), $percent));
    }
}

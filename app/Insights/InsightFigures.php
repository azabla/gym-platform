<?php

declare(strict_types=1);

namespace App\Insights;

use App\Domains\Organizations\Models\Organization;

/**
 * An insight's figures for the gym, the months and the branches, the same
 * for the panel, the staff API and the CSV files (ADR 0040).
 */
final class InsightFigures
{
    public function __construct(private GymInsights $insights, private OfferResults $offerResults) {}

    /**
     * @param  list<int>|null  $branchIds
     * @param  bool  $andTheWholeGym  whether profit takes in the whole gym's expenses (ADR 0047)
     * @return array<string, mixed>
     */
    public function of(Insight $insight, Organization $gym, int $months, ?array $branchIds, bool $andTheWholeGym = false): array
    {
        return match ($insight) {
            Insight::Profit => ['months' => $this->insights->profit($gym, $months, $branchIds, $andTheWholeGym), 'whole_gym_expenses' => $andTheWholeGym],
            Insight::Revenue => ['months' => $this->insights->revenue($gym, $months, $branchIds)],
            Insight::Discounts => $this->insights->discounts($gym, $months, $branchIds),
            Insight::OfferResults => ['offers' => $this->offerResults->of($gym, $months, $branchIds)],
            Insight::Renewals => ['months' => $this->insights->renewals($gym, $months, $branchIds)],
            Insight::BusyHours => $this->insights->busyHours($gym, $months, $branchIds),
            Insight::Members => ['months' => $this->insights->members($gym, $months, $branchIds)],
        };
    }
}

<?php

namespace Database\Seeders;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Seeder;

/**
 * The plans the platform charges gyms on (ADR 0045), each with more features
 * and higher limits than the one before (ADR 0081): three on offer and an
 * old one retired, so the admin panel's Plans list has something in each
 * state. Running it again changes nothing.
 */
class PlatformPlanSeeder extends Seeder
{
    /**
     * [name, a month, each extra branch, % off 3 / 6 / 12 months, retired]
     *
     * @var list<array{0: string, 1: string, 2: string, 3: int, 4: int, 5: int, 6: bool}>
     */
    private const PLANS = [
        ['Starter', '1,500', '0', 0, 0, 10, false],
        ['Standard', '2,000', '500', 5, 10, 15, false],
        ['Premium', '3,500', '750', 5, 10, 20, false],
        ['Founding partner', '1,000', '0', 0, 0, 0, true],
    ];

    public function run(): void
    {
        $starter = [Feature::OnlinePayments, Feature::Leads];
        $included = [
            'Starter' => [$starter, [Limit::Members->value => 150, Limit::Branches->value => 1, Limit::Staff->value => 5]],
            'Standard' => [[...$starter, Feature::Classes, Feature::Training, Feature::Shop, Feature::Invoices, Feature::Offers], [Limit::Members->value => 500, Limit::Branches->value => 3, Limit::Staff->value => 20]],
        ];

        foreach (self::PLANS as [$name, $monthly, $extraBranch, $three, $six, $twelve, $retired]) {
            $plan = PlatformPlan::query()->firstOrNew(['name' => $name]);

            if (! $plan->exists) {
                [$features, $limits] = $included[$name] ?? [Feature::cases(), []];
                $plan->fill([
                    'monthly_price' => Money::of($monthly),
                    'extra_branch_price' => Money::of($extraBranch),
                    'discount_3_months' => $three,
                    'discount_6_months' => $six,
                    'discount_12_months' => $twelve,
                ])->setToInclude($features, $limits)->save();
            }

            if ($retired && ! $plan->isRetired()) {
                $plan->retire();
            }
        }
    }
}

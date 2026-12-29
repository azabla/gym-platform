<?php

declare(strict_types=1);

namespace App\Domains\PlatformBilling\Models;

use App\Casts\AsMoney;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\PlatformBilling\NamesAnExtra;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * An extra's line on a gym's invoice, as it was when the invoice was issued
 * (ADR 0083). It is charged for each month of the invoice that starts while
 * the extra runs, VAT included, and the discount for paying several months at
 * once isn't taken off it. One the gym's plan includes isn't charged.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $gym_invoice_id
 * @property int $gym_extra_id
 * @property int $months
 * @property Money $monthly_price Stored in monthly_price_minor and currency.
 * @property Money $amount Stored in amount_minor and currency.
 * @property CarbonImmutable $paid_until the last day of the months it is charged for
 */
class GymInvoiceExtra extends Model
{
    use BelongsToOrganization, NamesAnExtra;

    /**
     * The lines, not saved, of an invoice for so many months from a day, on
     * the plan.
     *
     * @return list<self>
     */
    public static function linesFor(Organization $gym, PlatformPlan $plan, CarbonImmutable $startsOn, int $months): array
    {
        $extras = GymExtra::query()->acrossOrganizations()
            ->where('organization_id', $gym->getKey())
            ->where('monthly_price_minor', '>', 0)
            ->where(fn ($query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $startsOn->toDateString()))
            ->orderBy('id')
            ->get();
        $lines = [];

        foreach ($extras as $extra) {
            if ($extra->isInPlan($plan)) {
                continue;
            }

            $charged = array_filter(range(0, $months - 1), fn (int $month): bool => $extra->isRunningOn($startsOn->addMonthsNoOverflow($month)));

            if ($charged === []) {
                continue;
            }

            $line = new self;
            $line->forceFill([
                'organization_id' => $gym->getKey(),
                'gym_extra_id' => $extra->getKey(),
                'feature' => $extra->feature,
                'limit' => $extra->limit,
                'how_many' => $extra->how_many,
                'months' => count($charged),
                'monthly_price' => $extra->monthly_price,
                'amount' => $extra->monthly_price->multiply(count($charged)),
                'paid_until' => $startsOn->addMonthsNoOverflow(max($charged) + 1)->subDay(),
            ]);
            $lines[] = $line;
        }

        return $lines;
    }

    /**
     * What the lines come to.
     *
     * @param  iterable<self>  $lines
     */
    public static function totalOf(iterable $lines): Money
    {
        $total = Money::zero();

        foreach ($lines as $line) {
            $total = $total->add($line->amount);
        }

        return $total;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gym_invoice_id' => 'integer',
            'gym_extra_id' => 'integer',
            'feature' => Feature::class,
            'limit' => Limit::class,
            'how_many' => 'integer',
            'months' => 'integer',
            'monthly_price' => AsMoney::class.':monthly_price_minor,currency',
            'amount' => AsMoney::class.':amount_minor,currency',
            'paid_until' => 'immutable_date',
        ];
    }
}

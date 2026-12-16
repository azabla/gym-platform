<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Billing\Policies\ChargePolicy;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ChargeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A charge on the gym's price list for invoices (ADR 0071), such as
 * "Locker for a month" at 300 ETB. Staff pick it for an invoice line, which
 * keeps its own description and price, so changing or archiving a charge
 * leaves invoices already raised as they were.
 *
 * @property int $id
 * @property string $name
 * @property Money $price
 */
#[Fillable(['name', 'price'])]
#[UseFactory(ChargeFactory::class)]
#[UsePolicy(ChargePolicy::class)]
class Charge extends Model
{
    /** @use HasFactory<ChargeFactory> */
    use BelongsToOrganization, HasFactory, LogsMoneyChanges, SoftDeletes;

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::ChargePriced;
    }

    /**
     * A new charge's price, or a change of price (ADR 0046).
     *
     * @return array<string, scalar|Money|CarbonImmutable|null>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged('price_minor')) {
            return null;
        }

        return [
            'charge' => $this->name,
            'from' => $created ? null : Money::ofMinor((int) $this->getRawOriginal('price_minor'))->format(),
            'to' => $this->price,
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => AsMoney::class.':price_minor,currency',
        ];
    }
}

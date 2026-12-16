<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Billing\Policies\ProductPolicy;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Something the gym sells at the desk (ADR 0073), such as water at 25 ETB.
 * Its stock is kept at each branch (StockMovement); a sale keeps its own
 * lines, so changing or archiving a product leaves past sales as they were.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property Money $price
 * @property int|null $cost_minor
 * @property int $low_stock_at
 * @property CarbonImmutable|null $deleted_at
 */
#[Fillable(['name', 'price', 'cost_minor', 'low_stock_at'])]
#[UseFactory(ProductFactory::class)]
#[UsePolicy(ProductPolicy::class)]
class Product extends Model
{
    /** @use HasFactory<ProductFactory> */
    use BelongsToOrganization, HasFactory, LogsMoneyChanges, SoftDeletes;

    /** @return HasMany<StockMovement, $this> */
    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }

    /**
     * What one cost the gym, when known.
     */
    public function cost(): ?Money
    {
        return $this->cost_minor === null ? null : Money::ofMinor($this->cost_minor, $this->price->currency);
    }

    /**
     * Whether a level of it is running low: at or under its low-stock level.
     */
    public function isLowAt(int $level): bool
    {
        return $level <= $this->low_stock_at;
    }

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::ProductPriced;
    }

    /**
     * A new product's price, or a change of its price or cost (ADR 0046).
     *
     * @return array<string, scalar|Money|CarbonImmutable|null>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged(['price_minor', 'cost_minor'])) {
            return null;
        }

        $wasCost = $this->getRawOriginal('cost_minor');

        return [
            'product' => $this->name,
            'from' => $created ? null : Money::ofMinor((int) $this->getRawOriginal('price_minor'))->format(),
            'to' => $this->price,
            'cost' => $this->cost()?->format(),
            'was_cost' => $created || $wasCost === null ? null : Money::ofMinor((int) $wasCost)->format(),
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
            'cost_minor' => 'integer',
            'low_stock_at' => 'integer',
        ];
    }
}

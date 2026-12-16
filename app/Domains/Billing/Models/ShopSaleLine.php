<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One product on a desk shop sale (ADR 0073): its name, how many and the
 * price each when sold, and what one cost the gym then, if known.
 *
 * @property int $id
 * @property int $shop_sale_id
 * @property int $product_id
 * @property string $description
 * @property int $quantity
 * @property Money $unit_price
 * @property Money $amount
 * @property int|null $unit_cost_minor
 */
class ShopSaleLine extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    /**
     * What the line cost the gym, when the product's cost was known.
     */
    public function cost(): ?Money
    {
        return $this->unit_cost_minor === null ? null : Money::ofMinor($this->unit_cost_minor * $this->quantity, $this->amount->currency);
    }

    /** @return BelongsTo<ShopSale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(ShopSale::class, 'shop_sale_id');
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price' => AsMoney::class.':unit_price_minor,currency',
            'amount' => AsMoney::class.':amount_minor,currency',
            'unit_cost_minor' => 'integer',
        ];
    }
}

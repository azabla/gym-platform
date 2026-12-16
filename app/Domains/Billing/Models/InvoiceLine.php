<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of an invoice (ADR 0071): a description, a quantity and a price
 * each, picked from the price list (charge_id) or typed. It keeps its own
 * words and price, whatever happens to the charge later.
 *
 * @property int $id
 * @property int|null $charge_id
 * @property string $description
 * @property int $quantity
 * @property Money $unit_price
 * @property Money $amount
 */
class InvoiceLine extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Charge, $this> */
    public function charge(): BelongsTo
    {
        return $this->belongsTo(Charge::class)->withTrashed();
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
        ];
    }
}

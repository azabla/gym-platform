<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Billing\Enums\MissedFeeKind;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The fee for one place in a class, or one training session, cancelled late
 * or missed (ADR 0087): the invoice it was charged with, or the staff member
 * who left it off. One at most for each. Written only by MissedFees.
 *
 * @property int $id
 * @property int|null $class_booking_id
 * @property int|null $training_session_id
 * @property MissedFeeKind $kind
 * @property Money $amount
 * @property int|null $invoice_id
 * @property int|null $left_off_by_staff_id
 * @property-read Invoice|null $invoice
 */
class MissedFee extends Model
{
    use BelongsToOrganization;

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'class_booking_id' => 'integer',
            'training_session_id' => 'integer',
            'kind' => MissedFeeKind::class,
            'amount' => AsMoney::class.':amount_minor,currency',
            'invoice_id' => 'integer',
            'left_off_by_staff_id' => 'integer',
        ];
    }
}

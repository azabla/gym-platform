<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One part of an agreement to pay in parts (ADR 0077): so much by a day.
 * Whether it is paid is worked out by PaymentAgreement::standingsOf().
 *
 * @property int $id
 * @property int $organization_id
 * @property int $payment_agreement_id
 * @property int $number
 * @property CarbonImmutable $due_on
 * @property Money $amount
 */
class AgreedPart extends Model
{
    use BelongsToOrganization;

    public $timestamps = false;

    /** @return BelongsTo<PaymentAgreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(PaymentAgreement::class, 'payment_agreement_id');
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'due_on' => 'immutable_date',
            'amount' => AsMoney::class.':amount_minor,currency',
        ];
    }
}

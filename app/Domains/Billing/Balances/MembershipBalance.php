<?php

declare(strict_types=1);

namespace App\Domains\Billing\Balances;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;

/**
 * Where a membership, training pack, class pass or invoice stands with its money: how much has
 * been paid towards it, after refunds, how much is still due, and how much is
 * left to give back. A cancelled one owes nothing more, and what was paid can
 * be refunded. A membership changed to another plan owes only the part used,
 * and anything paid above that which didn't move to the new plan can be
 * refunded (ADR 0078). Worked out from the payments, never stored. See ADR
 * 0008 and ADR 0052.
 */
final readonly class MembershipBalance
{
    private function __construct(
        public Money $amountPaid,
        public Money $balanceDue,
        public Money $leftToRefund,
    ) {}

    /**
     * The balance of the membership or training pack, given what has been paid
     * towards it after refunds.
     */
    public static function of(Membership|TrainingPack|ClassPass|Invoice|ShopSale $sold, Money $amountPaid): self
    {
        $charged = match (true) {
            $sold instanceof Invoice, $sold instanceof ShopSale => $sold->total,
            $sold instanceof Membership => $sold->charged(),
            default => $sold->price,
        };
        $nothing = Money::zero($charged->currency);

        if (($sold instanceof ShopSale ? $sold->voided_at : $sold->cancelled_at) !== null) {
            return new self($amountPaid, $nothing, $amountPaid);
        }

        $balanceDue = $charged->subtract($amountPaid);

        return $balanceDue->isNegative()
            ? new self($amountPaid, $nothing, $balanceDue->negate())
            : new self($amountPaid, $balanceDue, $nothing);
    }
}

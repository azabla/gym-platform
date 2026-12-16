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
 * been paid towards it, after refunds, and how much is still due. A cancelled
 * one owes nothing more. Worked out from the payments, never stored. See ADR
 * 0008 and ADR 0052.
 */
final readonly class MembershipBalance
{
    private function __construct(
        public Money $amountPaid,
        public Money $balanceDue,
    ) {}

    /**
     * The balance of the membership or training pack, given what has been paid
     * towards it after refunds.
     */
    public static function of(Membership|TrainingPack|ClassPass|Invoice|ShopSale $sold, Money $amountPaid): self
    {
        $price = $sold instanceof Invoice || $sold instanceof ShopSale ? $sold->total : $sold->price;
        $balanceDue = ($sold instanceof ShopSale ? $sold->voided_at : $sold->cancelled_at) === null
            ? $price->subtract($amountPaid)
            : Money::zero($price->currency);

        return new self($amountPaid, $balanceDue);
    }
}

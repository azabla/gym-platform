<?php

declare(strict_types=1);

namespace App\Domains\Billing\Balances;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;

/**
 * Where a membership or a training pack stands with its money: how much has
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
    public static function of(Membership|TrainingPack|ClassPass $sold, Money $amountPaid): self
    {
        $balanceDue = $sold->cancelled_at === null
            ? $sold->price->subtract($amountPaid)
            : Money::zero($sold->price->currency);

        return new self($amountPaid, $balanceDue);
    }
}

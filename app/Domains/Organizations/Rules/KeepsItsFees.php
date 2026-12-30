<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

use App\Domains\Organizations\Models\GymRules;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A place in a class or a training session keeps the fees for cancelling late
 * and not coming that were in force when it was booked (ADR 0087), so nobody
 * pays more than they were shown. When the fee is lower by then, the lower
 * one counts.
 *
 * @property int|null $late_cancel_fee_minor
 * @property int|null $no_show_fee_minor
 */
trait KeepsItsFees
{
    /** The branch whose fees count. */
    abstract protected function feesBranchId(): int;

    /** The fee for cancelling it late. */
    abstract protected static function lateCancelRule(): GymRule;

    /** The fee for not coming to it. */
    abstract protected static function noShowRule(): GymRule;

    /** Until when the member may give it up free. */
    abstract public function freeToCancelUntil(): CarbonImmutable;

    /** Whether the member has it at the moment: booked, and not started. */
    abstract protected function isBookedAt(CarbonImmutable $now): bool;

    /**
     * What cancelling it at the moment costs the member, or null when it is
     * free, or not theirs to cancel late.
     */
    public function feeToCancelAt(CarbonImmutable $now): ?Money
    {
        return $this->isBookedAt($now) && $now->greaterThan($this->freeToCancelUntil()) ? $this->lateCancelFee() : null;
    }

    /**
     * Keep the fees in force now. The caller saves it.
     */
    public function keepFeesInForce(): void
    {
        $this->forceFill([
            'late_cancel_fee_minor' => $this->feeInForce(static::lateCancelRule()),
            'no_show_fee_minor' => $this->feeInForce(static::noShowRule()),
        ]);
    }

    /**
     * What cancelling it late costs the member, or null for nothing.
     */
    public function lateCancelFee(): ?Money
    {
        return $this->theLower($this->late_cancel_fee_minor, static::lateCancelRule());
    }

    /**
     * What not coming to it costs the member, or null for nothing.
     */
    public function noShowFee(): ?Money
    {
        return $this->theLower($this->no_show_fee_minor, static::noShowRule());
    }

    private function theLower(?int $kept, GymRule $rule): ?Money
    {
        $fee = $kept === null ? 0 : min($kept, $this->feeInForce($rule) ?? 0);

        return $fee > 0 ? Money::ofMinor($fee) : null;
    }

    private function feeInForce(GymRule $rule): ?int
    {
        $fee = GymRules::at($this->feesBranchId(), $this->organization_id)->fee($rule);

        return $fee->isPositive() ? $fee->minor : null;
    }
}

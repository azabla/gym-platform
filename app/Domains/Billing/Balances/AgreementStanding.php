<?php

declare(strict_types=1);

namespace App\Domains\Billing\Balances;

use App\Domains\Billing\Enums\AgreedPartStatus;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Models\AgreedPart;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;

/**
 * How an agreement to pay in parts stands on a day (ADR 0077), worked out
 * from what is still owed on its sale, never stored. Payments fill the parts
 * in order, so what is still owed is owed on the last parts first; money
 * owed again after a payment is voided opens the parts again, and anything
 * more than the parts add up to is owed on the first.
 */
final readonly class AgreementStanding
{
    /**
     * @param  list<PartStanding>  $parts  in order
     * @param  Money  $owed  everything still owed on the parts
     * @param  Money  $late  what is owed on parts whose date has passed
     * @param  Money  $dueNow  what is late or due today or, with neither, the next part
     */
    private function __construct(
        public AgreementStatus $status,
        public array $parts,
        public Money $owed,
        public Money $late,
        public Money $dueNow,
    ) {}

    /**
     * @param  list<AgreedPart>  $parts  in order
     */
    public static function of(PaymentAgreement $agreement, array $parts, MembershipBalance $balance, CarbonImmutable $today): self
    {
        $nothing = Money::zero($balance->balanceDue->currency);

        if ($agreement->isEnded()) {
            return new self(
                AgreementStatus::Ended,
                array_map(fn (AgreedPart $part): PartStanding => new PartStanding($part, $nothing, AgreedPartStatus::Ended), $parts),
                $nothing,
                $nothing,
                $nothing,
            );
        }

        $left = $balance->balanceDue->isPositive() ? $balance->balanceDue : $nothing;
        $late = $dueToday = $nothing;
        $next = null;
        $standings = [];

        foreach (array_reverse($parts) as $part) {
            $owed = $part->number > 1 && $left->isGreaterThan($part->amount) ? $part->amount : $left;
            $left = $left->subtract($owed);

            $status = match (true) {
                ! $owed->isPositive() => AgreedPartStatus::Paid,
                $part->due_on->lessThan($today) => AgreedPartStatus::Late,
                $part->due_on->equalTo($today) => AgreedPartStatus::DueToday,
                default => AgreedPartStatus::Upcoming,
            };

            $late = $status === AgreedPartStatus::Late ? $late->add($owed) : $late;
            $dueToday = $status === AgreedPartStatus::DueToday ? $dueToday->add($owed) : $dueToday;
            $next = $owed->isPositive() ? $owed : $next;
            array_unshift($standings, new PartStanding($part, $owed, $status));
        }

        $dueByToday = $late->add($dueToday);

        return new self(
            match (true) {
                $late->isPositive() => AgreementStatus::Late,
                $next === null => AgreementStatus::Paid,
                default => AgreementStatus::OnTime,
            },
            $standings,
            $balance->balanceDue->isPositive() ? $balance->balanceDue : $nothing,
            $late,
            $dueByToday->isPositive() ? $dueByToday : ($next ?? $nothing),
        );
    }

    /**
     * The first part with something still owed on it, late or to come.
     */
    public function nextPart(): ?PartStanding
    {
        foreach ($this->parts as $standing) {
            if ($standing->owed->isPositive()) {
                return $standing;
            }
        }

        return null;
    }

    public function isLate(): bool
    {
        return $this->status === AgreementStatus::Late;
    }
}

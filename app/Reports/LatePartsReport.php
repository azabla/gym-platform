<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Balances\AgreementStanding;
use App\Domains\Billing\Balances\PartStanding;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Organizations\Models\Organization;

/**
 * Every sale with a part late, as of the gym's today, the longest late first
 * (ADR 0077): who it is, their phone, what it is for, since when and how
 * much, to call them.
 */
final class LatePartsReport extends Report
{
    /**
     * @param  list<int>|null  $branchIds
     */
    public function __construct(
        private readonly Organization $gym,
        private readonly ?array $branchIds = null,
    ) {}

    public function name(): string
    {
        return 'late-parts';
    }

    public function headings(): array
    {
        return ['Member', 'Phone', 'Branch', 'For', 'Late since', 'Days late', 'Late', 'Still owed', 'Currency', 'Parts', 'Agreed on', 'Agreed by', 'Note'];
    }

    public function rows(): iterable
    {
        $today = $this->gym->today();

        /** @var array<int, PaymentAgreement> $agreements */
        $agreements = PaymentAgreement::query()
            ->withStatusOn(AgreementStatus::Late, $today)
            ->atBranches($this->branchIds)
            ->with(['parts', 'member.homeBranch', 'membership.plan', 'trainingPack.package', 'trainingPack.branch', 'classPass.passType', 'classPass.branch', 'agreedBy.user'])
            ->orderBy('id')
            ->get()
            ->keyBy('id')
            ->all();

        $standings = PaymentAgreement::standingsOf($agreements, $today);
        uasort($standings, fn (AgreementStanding $a, AgreementStanding $b): int => $a->nextPart()?->part->due_on <=> $b->nextPart()?->part->due_on);

        foreach ($standings as $id => $standing) {
            $agreement = $agreements[$id];
            $lateSince = $standing->nextPart()?->part->due_on;
            $paid = count(array_filter($standing->parts, fn (PartStanding $part): bool => ! $part->owed->isPositive()));

            yield [
                (string) $agreement->member?->full_name,
                (string) $agreement->member?->phone,
                (string) (($agreement->trainingPack ?? $agreement->classPass)->branch->name ?? $agreement->member?->homeBranch?->name),
                $agreement->saleName(),
                $this->day($lateSince),
                $lateSince === null ? '' : (string) (int) $lateSince->diffInDays($today),
                $standing->late->toDecimal(),
                $standing->owed->toDecimal(),
                $standing->owed->currency->value,
                sprintf('%d of %d paid', $paid, count($standing->parts)),
                $this->day($agreement->agreed_on),
                (string) $agreement->agreedBy?->user?->name,
                (string) $agreement->note,
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->gym;
    }

    protected function describeDays(): string
    {
        return $this->gym->today()->toDateString();
    }
}

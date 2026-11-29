<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;

/**
 * Every member who still owes money, by home branch, the most owed first
 * (ADR 0050): what they owe, the plan and start of the oldest membership not
 * paid in full, and when they last paid, to call them.
 */
final class MembersWhoOweReport extends Report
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
        return 'members-who-owe';
    }

    public function headings(): array
    {
        return ['Member', 'Phone', 'Home branch', 'Owes', 'Currency', 'Oldest unpaid plan', 'Unpaid since', 'Last paid on'];
    }

    public function rows(): iterable
    {
        $owing = self::owing($this->branchIds);

        if ($owing === []) {
            return;
        }

        $memberIds = array_keys($owing);
        $members = Member::query()->whereKey($memberIds)->with('homeBranch')->get()->keyBy('id');
        $memberships = Membership::query()->whereIn('member_id', $memberIds)->notCancelled()->with(['plan' => fn ($query) => $query->withTrashed()])->orderBy('starts_on')->get();
        $balances = Payment::balancesOf($memberships->all());
        $lastPaid = Payment::query()
            ->join('memberships', 'memberships.id', '=', 'payments.membership_id')
            ->whereIn('memberships.member_id', $memberIds)
            ->whereNull('payments.voided_at')
            ->groupBy('memberships.member_id')
            ->selectRaw('memberships.member_id, MAX(payments.paid_on) AS last_paid_on')
            ->toBase()
            ->pluck('last_paid_on', 'member_id');

        arsort($owing);

        foreach ($owing as $memberId => $owed) {
            $member = $members->get($memberId);

            if ($member === null) {
                continue;
            }

            $oldestUnpaid = $memberships->first(fn (Membership $membership): bool => $membership->member_id === $memberId && $balances[$membership->id]->balanceDue->isPositive());

            yield [
                $member->full_name,
                (string) $member->phone,
                (string) $member->homeBranch?->name,
                Money::ofMinor($owed)->toDecimal(),
                Money::zero()->currency->value,
                (string) $oldestUnpaid?->plan?->name,
                $this->day($oldestUnpaid?->starts_on),
                (string) ($lastPaid[$memberId] ?? ''),
            ];
        }
    }

    /**
     * What each member at the branches owes, in minor units, for those who
     * owe anything.
     *
     * @param  list<int>|null  $branchIds
     * @return array<int, int>
     */
    public static function owing(?array $branchIds): array
    {
        $memberIds = array_map('intval', Member::query()->homeAtAnyOf($branchIds)->pluck('id')->all());
        $owing = [];

        foreach (Payment::balancesDueOf($memberIds) as $memberId => $balanceDue) {
            if ($balanceDue->isPositive()) {
                $owing[(int) $memberId] = $balanceDue->minor;
            }
        }

        return $owing;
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

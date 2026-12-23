<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\Organization;

/**
 * The friends members sent (ADR 0076), recorded in the period and
 * registered at the branches, oldest first: who sent them, their first real
 * plan, and the code the member got for it, used or not.
 */
final class ReferralsReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'referrals';
    }

    public function headings(): array
    {
        return [
            'Friend', 'Phone', 'Home branch', 'Sent by', 'Sent by phone', 'Recorded on',
            'First plan', 'First plan sold on', 'Reward code', 'Reward', 'Reward used',
        ];
    }

    public function rows(): iterable
    {
        $friends = Member::query()
            ->withTrashed()
            ->homeAtAnyOf($this->period->branchIds)
            ->whereNotNull('referred_by_member_id')
            ->where('referred_at', '>=', $this->period->startsAt())
            ->where('referred_at', '<', $this->period->endsBefore())
            ->with(['homeBranch', 'referredBy'])
            ->orderBy('referred_at')
            ->orderBy('id');

        foreach ($friends->lazy(self::CHUNK)->chunk(self::CHUNK) as $chunk) {
            $ids = $chunk->map(fn (Member $friend): int => $friend->id)->values()->all();
            $firstPlans = Referrals::firstRealPlansOf($ids);
            $rewards = PromoCode::query()
                ->withTrashed()
                ->withUsesCount()
                ->whereIn('referred_member_id', $ids)
                ->whereColumn('member_id', '!=', 'referred_member_id')
                ->get()
                ->keyBy('referred_member_id');

            foreach ($chunk as $friend) {
                $firstPlan = $firstPlans[$friend->id] ?? null;
                $reward = $rewards->get($friend->id);

                yield [
                    $friend->full_name,
                    (string) $friend->phone,
                    (string) $friend->homeBranch?->name,
                    (string) $friend->referredBy?->full_name,
                    (string) $friend->referredBy?->phone,
                    $this->day($friend->referred_at?->setTimezone($this->gym()->timezone)),
                    (string) $firstPlan?->plan?->name,
                    $this->day($firstPlan?->created_at?->setTimezone($this->gym()->timezone)),
                    (string) $reward?->code,
                    (string) $reward?->discount,
                    $reward === null ? '' : ($reward->usesCount() > 0 ? 'Yes' : 'No'),
                ];
            }
        }
    }

    protected function gym(): Organization
    {
        return $this->period->gym;
    }

    protected function describeDays(): string
    {
        return $this->period->describe();
    }
}

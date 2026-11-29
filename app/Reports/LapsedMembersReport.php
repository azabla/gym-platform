<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Attendance\Enums\CheckInResult;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;

/**
 * Members to win back (ADR 0050): those whose last membership ended 30 to
 * 90 days ago with nothing since, the most recent first, with their last
 * plan, its end, their phone and how often they came in its last month.
 */
final class LapsedMembersReport extends Report
{
    /** The fewest days since the last membership ended. */
    public const FROM_DAYS = 30;

    /** The most days since it ended. */
    public const UNTIL_DAYS = 90;

    /**
     * @param  list<int>|null  $branchIds
     */
    public function __construct(
        private readonly Organization $gym,
        private readonly ?array $branchIds = null,
    ) {}

    public function name(): string
    {
        return 'lapsed-members';
    }

    public function headings(): array
    {
        return ['Member', 'Phone', 'Home branch', 'Last plan', 'Ended on', 'Days since', 'Visits in its last month'];
    }

    public function rows(): iterable
    {
        $today = $this->gym->today();
        $lapsed = self::lapsed($this->branchIds, $today);

        if ($lapsed === []) {
            return;
        }

        $members = Member::query()->whereKey(array_keys($lapsed))->with('homeBranch')->get()->keyBy('id');
        $lastMemberships = Membership::query()
            ->whereIn('member_id', array_keys($lapsed))
            ->notCancelled()
            ->with(['plan' => fn ($query) => $query->withTrashed()])
            ->orderByDesc('ends_on')
            ->get()
            ->unique('member_id')
            ->keyBy('member_id');

        arsort($lapsed);

        foreach (array_keys($lapsed) as $memberId) {
            $member = $members->get($memberId);
            $membership = $lastMemberships->get($memberId);

            if ($member === null || $membership === null) {
                continue;
            }

            $visits = CheckIn::query()
                ->where('member_id', $memberId)
                ->where('result', CheckInResult::Allowed)
                ->where('checked_in_at', '>=', CarbonImmutable::parse($membership->ends_on->subDays(29)->toDateString(), $this->gym->timezone)->utc())
                ->where('checked_in_at', '<', CarbonImmutable::parse($membership->ends_on->addDay()->toDateString(), $this->gym->timezone)->utc())
                ->count();

            yield [
                $member->full_name,
                (string) $member->phone,
                (string) $member->homeBranch?->name,
                (string) $membership->plan?->name,
                $this->day($membership->ends_on),
                (string) (int) $membership->ends_on->diffInDays($today),
                (string) $visits,
            ];
        }
    }

    /**
     * The members at the branches whose last membership ended 30 to 90 days
     * before today, by id, with that end as a sortable string.
     *
     * @param  list<int>|null  $branchIds
     * @return array<int, string>
     */
    public static function lapsed(?array $branchIds, CarbonImmutable $today): array
    {
        return Membership::query()
            ->notCancelled()
            ->ofMembersAtAnyOf($branchIds)
            ->whereIn('member_id', Member::query()->select('id'))
            ->groupBy('member_id')
            ->havingRaw('MAX(ends_on) BETWEEN ? AND ?', [$today->subDays(self::UNTIL_DAYS)->toDateString(), $today->subDays(self::FROM_DAYS)->toDateString()])
            ->selectRaw('member_id, MAX(ends_on) AS last_ended_on')
            ->toBase()
            ->pluck('last_ended_on', 'member_id')
            ->mapWithKeys(fn (mixed $endedOn, mixed $memberId): array => [(int) $memberId => (string) $endedOn])
            ->all();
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

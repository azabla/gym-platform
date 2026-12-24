<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Visits;

use App\Domains\Memberships\Models\Membership;
use Carbon\CarbonImmutable;

/**
 * Counts the visits of visit packs (ADR 0016): the days, where the gym is,
 * a membership was used on, by a check-in or a class, from every source the
 * app wires in (ADR 0063). Coming back the same day, at any branch or for a
 * class, is the same visit. Booked days not yet used hold a visit. Worked
 * out each time, never stored, so there is no counter to get wrong.
 */
final class Visits
{
    /**
     * @param  iterable<VisitDays>  $sources
     */
    public function __construct(private readonly iterable $sources) {}

    /**
     * The visits used on each of the memberships, keyed by membership id.
     *
     * @return array<int, int>
     */
    public function usedOn(string $timezone, Membership ...$memberships): array
    {
        return array_map('count', $this->usedDaysOf($timezone, $memberships));
    }

    /**
     * The visits held by booked days not used yet, keyed by membership id.
     *
     * @return array<int, int>
     */
    public function heldOn(string $timezone, Membership ...$memberships): array
    {
        return array_map('count', $this->heldDaysOf($timezone, $memberships));
    }

    /**
     * The visits still free on each pack, used and held ones taken away,
     * keyed by membership id; null for a membership without a visit limit.
     *
     * @return array<int, int|null>
     */
    public function freeOn(string $timezone, Membership ...$memberships): array
    {
        $used = $this->usedOn($timezone, ...$memberships);
        $held = $this->heldOn($timezone, ...$memberships);
        $free = [];

        foreach ($memberships as $membership) {
            $free[$membership->id] = $membership->visit_limit === null ? null : max(0, $membership->visit_limit - $used[$membership->id] - $held[$membership->id]);
        }

        return $free;
    }

    /**
     * The visits used on the membership before the day.
     */
    public function usedBefore(Membership $membership, CarbonImmutable $day, string $timezone): int
    {
        return count(array_filter(
            $this->usedDaysOf($timezone, [$membership])[$membership->id],
            fn (string $used): bool => $used < $day->toDateString(),
        ));
    }

    /**
     * Whether the membership was used on the day, so coming again uses nothing.
     */
    public function usedOnDay(Membership $membership, CarbonImmutable $day, string $timezone): bool
    {
        return in_array($day->toDateString(), $this->usedDaysOf($timezone, [$membership])[$membership->id], true);
    }

    /**
     * Whether the day is one the membership holds a visit for, such as a
     * booked class, so coming that day uses the visit already held.
     */
    public function heldForDay(Membership $membership, CarbonImmutable $day, string $timezone): bool
    {
        return in_array($day->toDateString(), $this->heldDaysFor($membership, $timezone), true);
    }

    /**
     * The days held, earliest first.
     *
     * @return list<string>
     */
    public function heldDaysFor(Membership $membership, string $timezone): array
    {
        return $this->heldDaysOf($timezone, [$membership])[$membership->id];
    }

    /**
     * @param  array<int, Membership>  $memberships
     * @return array<int, list<string>>
     */
    private function usedDaysOf(string $timezone, array $memberships): array
    {
        $ids = array_values(array_map(fn (Membership $membership): int => $membership->id, $memberships));

        if ($ids === []) {
            return [];
        }

        $days = array_fill_keys($ids, []);

        foreach ($this->sources as $source) {
            foreach ($source->usedDays($timezone, $ids) as $id => $used) {
                $days[$id] = [...($days[$id] ?? []), ...$used];
            }
        }

        return array_map(fn (array $used): array => self::distinctSorted($used), $days);
    }

    /**
     * The days each membership holds, earliest first, keyed by membership id.
     *
     * @return array<int, list<string>>
     */
    public function heldDaysOn(string $timezone, Membership ...$memberships): array
    {
        return $this->heldDaysOf($timezone, $memberships);
    }

    /**
     * Held days that aren't used days, from every source.
     *
     * @param  array<int, Membership>  $memberships
     * @return array<int, list<string>>
     */
    private function heldDaysOf(string $timezone, array $memberships): array
    {
        $ids = array_values(array_map(fn (Membership $membership): int => $membership->id, $memberships));

        if ($ids === []) {
            return [];
        }

        $days = array_fill_keys($ids, []);

        foreach ($this->sources as $source) {
            foreach ($source->heldDays($timezone, $ids) as $id => $held) {
                $days[$id] = [...($days[$id] ?? []), ...$held];
            }
        }

        $used = $this->usedDaysOf($timezone, $memberships);
        $free = [];

        foreach ($ids as $id) {
            $free[$id] = array_values(array_diff(self::distinctSorted($days[$id]), $used[$id]));
        }

        return $free;
    }

    /**
     * @param  list<string>  $days
     * @return list<string>
     */
    private static function distinctSorted(array $days): array
    {
        $days = array_values(array_unique($days));
        sort($days);

        return $days;
    }
}

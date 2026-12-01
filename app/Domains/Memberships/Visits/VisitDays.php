<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Visits;

/**
 * A part of the app that uses or holds visits of visit packs (ADR 0063),
 * such as check-ins at the door or classes. Each gives days, where the gym
 * is, as Y-m-d; the same day from two sources is one visit.
 */
interface VisitDays
{
    /**
     * The days each membership was used on, keyed by membership id.
     *
     * @param  list<int>  $membershipIds
     * @return array<int, list<string>>
     */
    public function usedDays(string $timezone, array $membershipIds): array;

    /**
     * The days each membership is booked for but not used yet, keyed by
     * membership id: they hold a visit until then.
     *
     * @param  list<int>  $membershipIds
     * @return array<int, list<string>>
     */
    public function heldDays(string $timezone, array $membershipIds): array;
}

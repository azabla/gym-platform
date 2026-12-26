<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Statutory;

use Carbon\CarbonImmutable;

/**
 * Picks the rates in force in a month (ADR 0080) from tables kept by their
 * first month, "2025-07", oldest first: the last one started by then, or the
 * oldest for a month before them all.
 */
final class DatedTable
{
    /**
     * @template TTable
     *
     * @param  non-empty-array<string, TTable>  $tables
     * @return TTable
     */
    public static function inMonth(array $tables, CarbonImmutable $month): mixed
    {
        $inForce = reset($tables);

        foreach ($tables as $firstMonth => $table) {
            if ($firstMonth <= $month->format('Y-m')) {
                $inForce = $table;
            }
        }

        return $inForce;
    }
}

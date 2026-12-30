<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use Carbon\CarbonImmutable;

/**
 * Swaps of shifts in words (ADR 0085).
 */
final class SwapTexts
{
    /**
     * "Tue 8 Dec · 06:00–14:00 · Bole".
     */
    public static function shift(Shift $shift, string $timezone): string
    {
        return self::when($shift->starts_at, $shift->ends_at, $shift->branch?->name, $timezone);
    }

    public static function offered(ShiftSwap $swap, string $timezone): string
    {
        return self::when($swap->starts_at, $swap->ends_at, $swap->branch?->name, $timezone);
    }

    /**
     * The colleague's shift in return, or null when they only take one.
     */
    public static function inReturn(ShiftSwap $swap, string $timezone): ?string
    {
        return $swap->back_starts_at === null || $swap->back_ends_at === null
            ? null
            : self::when($swap->back_starts_at, $swap->back_ends_at, $swap->backBranch?->name, $timezone);
    }

    /**
     * What approving does, for the manager: a line for each shift.
     *
     * @return list<string>
     */
    public static function whatChanges(ShiftSwap $swap, string $timezone): array
    {
        [$asker, $colleague] = [(string) $swap->staff?->user?->name, (string) $swap->colleague?->user?->name];
        $back = self::inReturn($swap, $timezone);

        return array_values(array_filter([
            __(':name works :shift instead of :other.', ['name' => $colleague, 'shift' => self::offered($swap, $timezone), 'other' => $asker]),
            $back === null ? null : __(':name works :shift instead of :other.', ['name' => $asker, 'shift' => $back, 'other' => $colleague]),
            $swap->note,
        ]));
    }

    /**
     * On whose word an open swap waits, beside the shift it is about.
     */
    public static function waiting(ShiftSwap $swap): string
    {
        return match (true) {
            $swap->status === SwapStatus::Accepted => __('Swap waits for approval'),
            $swap->colleague === null => __('Offered to everyone'),
            default => __('Swap waits for :name', ['name' => (string) $swap->colleague->user?->name]),
        };
    }

    private static function when(CarbonImmutable $startsAt, CarbonImmutable $endsAt, ?string $branch, string $timezone): string
    {
        $startsAt = $startsAt->setTimezone($timezone);

        return implode(' · ', array_filter([Dates::dayOfWeek($startsAt), $startsAt->format('H:i').'–'.$endsAt->setTimezone($timezone)->format('H:i'), $branch]));
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\ShiftStanding;

/**
 * Shifts in words (ADR 0079), the same on every page: when one is, how long,
 * and how it went.
 */
final class ShiftTexts
{
    /**
     * "06:00–14:00", where the gym is.
     */
    public static function hours(Shift $shift, string $timezone): string
    {
        return $shift->starts_at->setTimezone($timezone)->format('H:i').'–'.$shift->ends_at->setTimezone($timezone)->format('H:i');
    }

    /**
     * How long, from minutes: "8 h", "45 min" or "7 h 30 min".
     */
    public static function duration(int $minutes): string
    {
        [$hours, $rest] = [intdiv($minutes, 60), $minutes % 60];

        return match (true) {
            $hours === 0 => __(':minutes min', ['minutes' => $rest]),
            $rest === 0 => __(':hours h', ['hours' => $hours]),
            default => __(':hours h :minutes min', ['hours' => $hours, 'minutes' => $rest]),
        };
    }

    /**
     * How the shift stands, or null when there is nothing to say: it is to
     * come, went as it should, or wasn't checked.
     */
    public static function standing(ShiftStanding $standing): ?string
    {
        $late = $standing->minutesLate > 0 ? __(':time late', ['time' => self::duration($standing->minutesLate)]) : null;
        $early = $standing->minutesEarly > 0 ? __('left :time early', ['time' => self::duration($standing->minutesEarly)]) : null;

        return match ($standing->state) {
            ShiftState::Late => __('not in yet'),
            ShiftState::Missed => __('missed'),
            ShiftState::In => $late ?? __('in'),
            ShiftState::Out => __('gone out'),
            ShiftState::Worked => $late !== null && $early !== null ? "{$late}, {$early}" : $late ?? $early,
            ShiftState::Off, ShiftState::ToCome, ShiftState::NotChecked => null,
        };
    }

    public static function color(ShiftStanding $standing): string
    {
        return match ($standing->state) {
            ShiftState::Late, ShiftState::Missed => 'danger',
            ShiftState::In, ShiftState::Out, ShiftState::Worked => $standing->minutesLate > 0 || $standing->minutesEarly > 0 ? 'warning' : 'success',
            ShiftState::ToCome => 'info',
            ShiftState::Off, ShiftState::NotChecked => 'gray',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Filament\Forms\Components\Toggle;

/**
 * Asks staff who cancel a place or a session too late to be free whether the
 * member pays the fee (ADR 0087): yes, unless they leave it off.
 */
final class LateFeeField
{
    public static function for(ClassBooking|TrainingSession $booked): Toggle
    {
        $fee = $booked->feeToCancelAt(CarbonImmutable::now());

        return Toggle::make('charge_fee')
            ->label(__('Charge the late cancel fee: :fee', ['fee' => (string) $fee?->format()]))
            ->helperText(__('It is too late for the member to cancel free. They get an invoice for it. Leaving it off is written in the money log.'))
            ->default(true)
            ->visible($fee !== null);
    }

    /**
     * What staff are told after marking a no-show that costs the member, or
     * null when it costs nothing.
     */
    public static function noteOnNoShow(ClassBooking|TrainingSession $booked): ?string
    {
        $fee = $booked->noShowFee();

        return match (true) {
            $fee === null => null,
            $booked instanceof ClassBooking => __('The member is charged :fee in about an hour, unless you mark that they came.', ['fee' => $fee->format()]),
            default => __('The member is charged :fee in about an hour.', ['fee' => $fee->format()]),
        };
    }

    /**
     * Whether to charge it. Not asked, because there was none when the form
     * opened, it isn't charged either.
     *
     * @param  array<string, mixed>  $data
     */
    public static function charged(array $data): bool
    {
        return (bool) ($data['charge_fee'] ?? false);
    }
}

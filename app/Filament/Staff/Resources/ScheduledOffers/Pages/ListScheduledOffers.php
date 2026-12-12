<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ScheduledOffers\Pages;

use App\Filament\Staff\Actions\ScheduleForAudienceAction;
use App\Filament\Staff\Resources\ScheduledOffers\ScheduledOfferResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Offers for members chosen are scheduled from the Members list (Give a
 * promo code); offers for an audience from here (ADR 0065).
 */
class ListScheduledOffers extends ListRecords
{
    protected static string $resource = ScheduledOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ScheduleForAudienceAction::make(),
        ];
    }
}

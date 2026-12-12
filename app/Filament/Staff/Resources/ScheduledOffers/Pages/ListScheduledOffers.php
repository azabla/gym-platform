<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ScheduledOffers\Pages;

use App\Filament\Staff\Resources\ScheduledOffers\ScheduledOfferResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Offers are scheduled from the Members list (Give a promo code), so this
 * list has no Add button.
 */
class ListScheduledOffers extends ListRecords
{
    protected static string $resource = ScheduledOfferResource::class;
}

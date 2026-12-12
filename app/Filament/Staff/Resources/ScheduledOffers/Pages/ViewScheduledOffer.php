<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ScheduledOffers\Pages;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Filament\Staff\Resources\ScheduledOffers\ScheduledOfferResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewScheduledOffer extends ViewRecord
{
    protected static string $resource = ScheduledOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->visible(fn (ScheduledOffer $record): bool => ScheduledOfferResource::canEdit($record)),
            ScheduledOfferResource::cancelAction(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingOffers\Pages;

use App\Domains\Memberships\Models\RepeatingOffer;
use App\Filament\Staff\Resources\RepeatingOffers\RepeatingOfferResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewRepeatingOffer extends ViewRecord
{
    protected static string $resource = RepeatingOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->visible(fn (RepeatingOffer $record): bool => RepeatingOfferResource::canEdit($record)),
            RepeatingOfferResource::stopAction(),
        ];
    }
}

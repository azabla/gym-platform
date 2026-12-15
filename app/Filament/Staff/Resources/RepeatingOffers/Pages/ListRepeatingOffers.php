<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingOffers\Pages;

use App\Filament\Staff\Resources\RepeatingOffers\RepeatingOfferResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRepeatingOffers extends ListRecords
{
    protected static string $resource = RepeatingOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('New repeating offer')),
        ];
    }
}

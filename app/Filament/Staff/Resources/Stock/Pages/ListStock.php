<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Stock\Pages;

use App\Filament\Staff\Resources\Stock\StockResource;
use Filament\Resources\Pages\ListRecords;

class ListStock extends ListRecords
{
    protected static string $resource = StockResource::class;

    protected function getHeaderActions(): array
    {
        return [
            StockResource::receiveAction(),
        ];
    }
}

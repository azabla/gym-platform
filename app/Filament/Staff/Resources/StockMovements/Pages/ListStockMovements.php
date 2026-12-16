<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\StockMovements\Pages;

use App\Filament\Staff\Resources\StockMovements\StockMovementResource;
use Filament\Resources\Pages\ListRecords;

class ListStockMovements extends ListRecords
{
    protected static string $resource = StockMovementResource::class;
}

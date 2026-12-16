<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ShopSales\Pages;

use App\Filament\Staff\Resources\ShopSales\ShopSaleResource;
use Filament\Resources\Pages\ViewRecord;

class ViewShopSale extends ViewRecord
{
    protected static string $resource = ShopSaleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ShopSaleResource::voidAction(),
        ];
    }
}

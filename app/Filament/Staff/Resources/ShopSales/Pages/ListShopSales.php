<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ShopSales\Pages;

use App\Filament\Staff\Actions\SellProductsAction;
use App\Filament\Staff\Resources\ShopSales\ShopSaleResource;
use Filament\Resources\Pages\ListRecords;

class ListShopSales extends ListRecords
{
    protected static string $resource = ShopSaleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            SellProductsAction::make()->color('primary'),
        ];
    }
}

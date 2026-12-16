<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\CashHandovers\Pages;

use App\Filament\Staff\Resources\CashHandovers\CashHandoverResource;
use Filament\Resources\Pages\ListRecords;

class ListCashHandovers extends ListRecords
{
    protected static string $resource = CashHandoverResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CashHandoverResource::handOverAction(),
        ];
    }
}

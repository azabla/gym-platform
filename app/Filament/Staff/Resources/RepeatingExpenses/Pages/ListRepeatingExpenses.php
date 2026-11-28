<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingExpenses\Pages;

use App\Filament\Staff\Resources\RepeatingExpenses\RepeatingExpenseResource;
use Filament\Resources\Pages\ListRecords;

class ListRepeatingExpenses extends ListRecords
{
    protected static string $resource = RepeatingExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            RepeatingExpenseResource::startAction(),
        ];
    }
}

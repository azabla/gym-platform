<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Expenses\Pages;

use App\Filament\Staff\Resources\Expenses\ExpenseResource;
use Filament\Resources\Pages\ListRecords;

class ListExpenses extends ListRecords
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExpenseResource::recordAction(),
        ];
    }
}

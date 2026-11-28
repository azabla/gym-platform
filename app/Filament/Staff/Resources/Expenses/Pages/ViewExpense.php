<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Expenses\Pages;

use App\Filament\Staff\Resources\Expenses\ExpenseResource;
use Filament\Resources\Pages\ViewRecord;

class ViewExpense extends ViewRecord
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ExpenseResource::voidAction(),
        ];
    }
}

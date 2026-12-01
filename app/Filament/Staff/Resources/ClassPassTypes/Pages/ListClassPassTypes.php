<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassPassTypes\Pages;

use App\Filament\Staff\Resources\ClassPassTypes\ClassPassTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListClassPassTypes extends ListRecords
{
    protected static string $resource = ClassPassTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('Add class pass')),
        ];
    }
}

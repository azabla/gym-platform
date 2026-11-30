<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassTypes\Pages;

use App\Filament\Staff\Resources\ClassTypes\ClassTypeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListClassTypes extends ListRecords
{
    protected static string $resource = ClassTypeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('Add class')),
        ];
    }
}

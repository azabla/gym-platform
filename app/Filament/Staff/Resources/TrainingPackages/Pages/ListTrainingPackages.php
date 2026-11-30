<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPackages\Pages;

use App\Filament\Staff\Resources\TrainingPackages\TrainingPackageResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTrainingPackages extends ListRecords
{
    protected static string $resource = TrainingPackageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('Add training package')),
        ];
    }
}

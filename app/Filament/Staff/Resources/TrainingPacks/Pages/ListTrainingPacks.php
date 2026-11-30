<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPacks\Pages;

use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use Filament\Resources\Pages\ListRecords;

class ListTrainingPacks extends ListRecords
{
    protected static string $resource = TrainingPackResource::class;
}

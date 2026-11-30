<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingSessions\Pages;

use App\Filament\Staff\Actions\BookSessionAction;
use App\Filament\Staff\Resources\TrainingSessions\TrainingSessionResource;
use Filament\Resources\Pages\ListRecords;

class ListTrainingSessions extends ListRecords
{
    protected static string $resource = TrainingSessionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            BookSessionAction::make(),
        ];
    }
}

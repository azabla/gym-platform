<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassSchedules\Pages;

use App\Filament\Staff\Resources\ClassSchedules\ClassScheduleResource;
use Filament\Resources\Pages\ListRecords;

class ListClassSchedules extends ListRecords
{
    protected static string $resource = ClassScheduleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ClassScheduleResource::addAction(),
        ];
    }
}

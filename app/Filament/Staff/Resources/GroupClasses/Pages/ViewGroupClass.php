<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\GroupClasses\Pages;

use App\Filament\Staff\Resources\GroupClasses\GroupClassResource;
use Filament\Resources\Pages\ViewRecord;

class ViewGroupClass extends ViewRecord
{
    protected static string $resource = GroupClassResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GroupClassResource::changeAction(),
            GroupClassResource::cancelAction(),
        ];
    }
}

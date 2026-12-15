<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingAnnouncements\Pages;

use App\Filament\Staff\Resources\RepeatingAnnouncements\RepeatingAnnouncementResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRepeatingAnnouncements extends ListRecords
{
    protected static string $resource = RepeatingAnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label(__('New repeating announcement')),
        ];
    }
}

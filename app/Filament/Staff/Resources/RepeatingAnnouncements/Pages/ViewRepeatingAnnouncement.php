<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingAnnouncements\Pages;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Filament\Staff\Resources\RepeatingAnnouncements\RepeatingAnnouncementResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewRepeatingAnnouncement extends ViewRecord
{
    protected static string $resource = RepeatingAnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->visible(fn (RepeatingAnnouncement $record): bool => RepeatingAnnouncementResource::canEdit($record)),
            RepeatingAnnouncementResource::stopAction(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Leads\Pages;

use App\Filament\Staff\Resources\Leads\LeadActions;
use App\Filament\Staff\Resources\Leads\LeadResource;
use Filament\Resources\Pages\ViewRecord;

class ViewLead extends ViewRecord
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LeadActions::logNote(),
            LeadActions::text(),
            LeadActions::startTrial(),
            LeadActions::register(),
            LeadActions::followUp(),
            LeadActions::change(),
            LeadActions::lose(),
            LeadActions::reopen(),
            LeadActions::erase(),
        ];
    }
}

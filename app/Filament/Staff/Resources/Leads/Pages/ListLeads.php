<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Leads\Pages;

use App\Filament\Staff\Resources\Leads\LeadActions;
use App\Filament\Staff\Resources\Leads\LeadResource;
use Filament\Resources\Pages\ListRecords;

class ListLeads extends ListRecords
{
    protected static string $resource = LeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            LeadActions::add(),
        ];
    }
}

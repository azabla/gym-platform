<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\SupportVisits\Pages;

use App\Filament\Staff\Resources\SupportVisits\SupportVisitResource;
use Filament\Resources\Pages\ListRecords;

class ListSupportVisits extends ListRecords
{
    protected static string $resource = SupportVisitResource::class;
}

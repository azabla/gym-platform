<?php

declare(strict_types=1);

namespace App\Filament\Admin\Resources\PlanRequests\Pages;

use App\Filament\Admin\Resources\PlanRequests\PlanRequestResource;
use Filament\Resources\Pages\ListRecords;

class ListPlanRequests extends ListRecords
{
    protected static string $resource = PlanRequestResource::class;
}

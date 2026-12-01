<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassPasses\Pages;

use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use Filament\Resources\Pages\ListRecords;

class ListClassPasses extends ListRecords
{
    protected static string $resource = ClassPassResource::class;
}

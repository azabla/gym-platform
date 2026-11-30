<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassBookings\Pages;

use App\Filament\Staff\Resources\ClassBookings\ClassBookingResource;
use Filament\Resources\Pages\ListRecords;

class ListClassBookings extends ListRecords
{
    protected static string $resource = ClassBookingResource::class;
}

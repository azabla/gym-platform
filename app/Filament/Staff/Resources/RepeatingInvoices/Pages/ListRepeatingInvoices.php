<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\RepeatingInvoices\Pages;

use App\Filament\Staff\Resources\RepeatingInvoices\RepeatingInvoiceResource;
use Filament\Resources\Pages\ListRecords;

class ListRepeatingInvoices extends ListRecords
{
    protected static string $resource = RepeatingInvoiceResource::class;
}

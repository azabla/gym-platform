<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Invoices\Pages;

use App\Filament\Staff\Actions\CreatePaymentLinkAction;
use App\Filament\Staff\Actions\SendPaymentLinkAction;
use App\Filament\Staff\Actions\TakePaymentAction;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use Filament\Resources\Pages\ViewRecord;

class ViewInvoice extends ViewRecord
{
    protected static string $resource = InvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [
            TakePaymentAction::make(),
            CreatePaymentLinkAction::make(),
            SendPaymentLinkAction::make(),
            InvoiceResource::cancelAction(),
        ];
    }
}

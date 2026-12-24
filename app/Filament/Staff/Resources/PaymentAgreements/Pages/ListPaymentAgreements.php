<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\PaymentAgreements\Pages;

use App\Filament\Staff\Resources\PaymentAgreements\PaymentAgreementResource;
use Filament\Resources\Pages\ListRecords;

class ListPaymentAgreements extends ListRecords
{
    protected static string $resource = PaymentAgreementResource::class;
}

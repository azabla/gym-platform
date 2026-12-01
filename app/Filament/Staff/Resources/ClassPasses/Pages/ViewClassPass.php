<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassPasses\Pages;

use App\Filament\Staff\Actions\RefundAction;
use App\Filament\Staff\Actions\TakePaymentAction;
use App\Filament\Staff\Resources\ClassPasses\ClassPassResource;
use Filament\Resources\Pages\ViewRecord;

class ViewClassPass extends ViewRecord
{
    protected static string $resource = ClassPassResource::class;

    protected function getHeaderActions(): array
    {
        return [
            TakePaymentAction::make(),
            RefundAction::make(),
            ClassPassResource::cancelAction(),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPacks\Pages;

use App\Filament\Staff\Actions\BookSessionAction;
use App\Filament\Staff\Actions\CreatePaymentLinkAction;
use App\Filament\Staff\Actions\RefundAction;
use App\Filament\Staff\Actions\SendPaymentLinkAction;
use App\Filament\Staff\Actions\TakePaymentAction;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use Filament\Resources\Pages\ViewRecord;

class ViewTrainingPack extends ViewRecord
{
    protected static string $resource = TrainingPackResource::class;

    protected function getHeaderActions(): array
    {
        return [
            BookSessionAction::make(),
            TakePaymentAction::make(),
            CreatePaymentLinkAction::make(),
            SendPaymentLinkAction::make(),
            RefundAction::make(),
            TrainingPackResource::cancelAction(),
        ];
    }
}

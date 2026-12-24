<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPacks\Pages;

use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Actions\AgreePartsAction;
use App\Filament\Staff\Actions\BookSessionAction;
use App\Filament\Staff\Actions\CreatePaymentLinkAction;
use App\Filament\Staff\Actions\EndAgreementAction;
use App\Filament\Staff\Actions\RefundAction;
use App\Filament\Staff\Actions\SendPaymentLinkAction;
use App\Filament\Staff\Actions\TakePaymentAction;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Members\Progress\MemberProgress;
use App\Filament\Staff\Resources\TrainingPacks\TrainingPackResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;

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
            AgreePartsAction::make(),
            EndAgreementAction::make(),
            RefundAction::make(),
            TrainingPackResource::cancelAction(),
            Action::make('progress')
                ->label(__('Progress'))
                ->icon(Heroicon::OutlinedChartBar)
                ->color('gray')
                ->visible(fn (TrainingPack $record): bool => $record->member !== null && MemberProgress::mayTrack($record->member))
                ->url(fn (TrainingPack $record): string => MemberResource::getUrl('view', ['record' => $record->member_id])),
        ];
    }
}

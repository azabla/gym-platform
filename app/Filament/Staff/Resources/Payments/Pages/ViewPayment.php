<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Payments\Pages;

use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Models\Payment;
use App\Filament\Staff\Actions\VoidPaymentAction;
use App\Filament\Staff\Resources\Payments\PaymentResource;
use App\Filament\Staff\Support\ReceiptText;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class ViewPayment extends ViewRecord
{
    protected static string $resource = PaymentResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('textReceipt')
                ->label(__('Send receipt by SMS'))
                ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                ->color('gray')
                ->visible(fn (Payment $record): bool => $record->type === PaymentType::Payment && $record->voided_at === null && Gate::allows('create', Payment::class))
                ->requiresConfirmation()
                ->modalIcon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                ->modalDescription(fn (Payment $record): string => __('Receipt :receipt for :amount, with what is still owed, goes by SMS to :phone.', [
                    'receipt' => $record->receipt_number,
                    'amount' => $record->amount->format(),
                    'phone' => (string) $record->membership->member->phone,
                ]))
                ->action(function (Payment $record): void {
                    if (! ReceiptText::send($record)) {
                        Notification::make()->warning()->title(__('The receipt was just texted. Try again in a minute.'))->send();

                        return;
                    }

                    Notification::make()->success()->title(__('Receipt sent by SMS.'))->send();
                }),
            VoidPaymentAction::make(),
        ];
    }
}

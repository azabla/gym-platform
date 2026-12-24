<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Exceptions\AgreementRefused;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainingPack;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * End the parts agreed for a sale without agreeing new ones (ADR 0077): the
 * money is still owed, with no dates and no reminders. For owners and
 * managers, with a reason.
 */
class EndAgreementAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'endAgreement';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('End agreement'))
            ->icon(Heroicon::OutlinedXCircle)
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->color('gray')
            ->modalDescription(__('What is owed stays owed, with no dates, and the member isn\'t reminded any more.'))
            ->visible(function (Membership|TrainingPack|ClassPass $record): bool {
                $running = PaymentAgreement::runningFor($record);

                return $running !== null && ! $running->isEnded() && Gate::allows('end', $running);
            })
            ->schema([
                Textarea::make('reason')->label(__('Reason'))
                    ->required()
                    ->maxLength(500)
                    ->rows(2),
            ])
            ->action(function (array $data, Membership|TrainingPack|ClassPass $record, Action $action): void {
                try {
                    PaymentAgreement::runningFor($record)?->end(app(CurrentStaff::class)->get(), (string) $data['reason']);
                } catch (AgreementRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Agreement ended.'))->send();
            });
    }
}

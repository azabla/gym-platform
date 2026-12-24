<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Chapa\Exceptions\ChapaRequestFailed;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\PaymentLinks\PaymentLinkResource;
use App\Rules\ValidMoneyAmount;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * A link to Chapa's payment page for what the member owes on the membership
 * training (ADR 0053) or a class pass (ADR 0057), with the API's rules
 * (StorePaymentLinkRequest, PaymentLink::refusalToOpen(),
 * refusalToOpenForTraining() and refusalToOpenForClassPass()).
 * The desk then copies the link from its page and sends it; a member with
 * the app sees it there too. See ADR 0009 and ADR 0029.
 */
class CreatePaymentLinkAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'createPaymentLink';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Create payment link'))
            ->icon(Heroicon::OutlinedLink)
            ->modalIcon(Heroicon::OutlinedLink)
            ->color('gray')
            ->visible(fn (Membership|TrainingPack|ClassPass|Invoice $record): bool => Gate::allows('create', PaymentLink::class) && $record->cancelled_at === null)
            ->modalDescription(__('A link to Chapa\'s payment page, to send the member. The money goes to the gym\'s Chapa account.'))
            ->schema(fn (Membership|TrainingPack|ClassPass|Invoice $record): array => [
                TextInput::make('amount')->label(__('Amount'))
                    ->required()
                    ->default(($record instanceof Invoice ? Payment::balanceOf($record)->balanceDue : PaymentAgreement::dueNowOn($record))->toDecimal())
                    ->rules(fn (): array => [new ValidMoneyAmount]),
                Select::make('branch_id')
                    ->label(__('Branch'))
                    ->required()
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->default(MemberResource::onlyBranchWorkedAt()),
            ])
            ->action(function (array $data, Membership|TrainingPack|ClassPass|Invoice $record, Action $action): void {
                $amount = Money::of((string) $data['amount'], ($record instanceof Invoice ? $record->total : $record->price)->currency);
                $refusal = match (true) {
                    $record instanceof TrainingPack => PaymentLink::refusalToOpenForTraining($record, $amount),
                    $record instanceof ClassPass => PaymentLink::refusalToOpenForClassPass($record, $amount),
                    $record instanceof Invoice => PaymentLink::refusalToOpenForInvoice($record, $amount),
                    default => PaymentLink::refusalToOpen($record, $amount),
                };

                if ($refusal !== null) {
                    Refusals::halt($action, $refusal);
                }

                try {
                    $branch = Branch::query()->findOrFail((int) $data['branch_id']);
                    $staff = app(CurrentStaff::class)->get();
                    $chapaAccount = ChapaAccount::query()->firstOrFail();
                    $paymentLink = match (true) {
                        $record instanceof TrainingPack => PaymentLink::openForTraining($record, $amount, $branch, $staff, $chapaAccount, route('api.v1.chapa.callback')),
                        $record instanceof ClassPass => PaymentLink::openForClassPass($record, $amount, $branch, $staff, $chapaAccount, route('api.v1.chapa.callback')),
                        $record instanceof Invoice => PaymentLink::openForInvoice($record, $amount, $branch, $staff, $chapaAccount, route('api.v1.chapa.callback')),
                        default => PaymentLink::open($record, $amount, $branch, $staff, $chapaAccount, route('api.v1.chapa.callback')),
                    };
                } catch (ChapaRequestFailed $exception) {
                    Notification::make()->danger()->title($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title(__('Payment link created. Copy it and send it to the member.'))->send();
                $action->redirect(PaymentLinkResource::getUrl('view', ['record' => $paymentLink]));
            });
    }
}

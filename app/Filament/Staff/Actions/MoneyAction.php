<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\ReceiptText;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Money taken for a membership, or given back on it, at the desk, with the
 * API's rules (StorePaymentRequest): an amount the membership's money allows,
 * a method other than Chapa, the transaction number for every method but cash
 * and never one already recorded, a branch the staff member works at, and
 * today unless an owner, manager or accountant backdates it. See ADR 0008 and
 * ADR 0018.
 */
abstract class MoneyAction extends Action
{
    /**
     * Why the money of the membership or training doesn't allow the amount, or null when it does.
     */
    abstract protected function refusal(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount): ?PaymentRefused;

    /**
     * Take or give back the money.
     */
    abstract protected function recordMoney(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount, PaymentMethod $method, ?string $reference, Branch $branch, CarbonImmutable $paidOn, Staff $staff): Payment;

    /**
     * The amount to suggest.
     */
    abstract protected function suggestedAmount(Membership|TrainingPack|ClassPass|Invoice $paidFor): Money;

    abstract protected function doneMessage(Payment $payment): string;

    /**
     * Whether the desk may text the receipt to the member as it takes the
     * money (ADR 0050).
     */
    protected function offersReceiptText(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->modalWidth(Width::Large)
            ->modalDescription(fn (Membership|TrainingPack|ClassPass|Invoice $record): string => self::moneySummaryOf($record))
            ->schema(fn (Membership|TrainingPack|ClassPass|Invoice $record): array => [
                TextInput::make('amount')->label(__('Amount'))
                    ->required()
                    ->prefix('ETB')
                    ->placeholder('2,500')
                    ->default($this->suggestedAmount($record)->toDecimal())
                    ->helperText(__('Write it as on a receipt, such as 2,500 or 1500.50.'))
                    ->rules(fn (): array => [new ValidMoneyAmount, self::moreThanZero()]),
                Select::make('method')->label(__('Method'))
                    ->required()
                    ->native(false)
                    ->options(collect(PaymentMethod::forTheDesk())
                        ->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => __($method->label())])
                        ->all())
                    ->live(),
                TextInput::make('reference')
                    ->label(__('Transaction number'))
                    ->placeholder(__('From the SMS or the bank slip, such as CJ12ABC34D'))
                    ->prefixIcon(Heroicon::OutlinedHashtag)
                    ->helperText(__('Each transaction number can be recorded once.'))
                    ->visible(fn (Get $get): bool => PaymentMethod::tryFrom((string) $get('method'))?->hasReference() ?? false)
                    ->required()
                    ->maxLength(100)
                    ->rules(fn (Get $get): array => [self::notRecordedAlready(PaymentMethod::tryFrom((string) $get('method')))]),
                Grid::make(2)->schema([
                    Select::make('branch_id')
                        ->label(__('Branch'))
                        ->required()
                        ->native(false)
                        ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->default(MemberResource::onlyBranchWorkedAt()),
                    DatePicker::make('paid_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('Paid on'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->maxDate(self::today()->toDateString())
                        ->default(self::today()->toDateString())
                        ->rules(fn (): array => [self::notInTheFuture(), self::notInThePastUnlessAllowed()]),
                ]),
                Toggle::make('text_receipt')
                    ->label(__('Text the receipt to the member'))
                    ->visible(fn (): bool => $this->offersReceiptText())
                    ->default(false),
            ])
            ->action(function (array $data, Membership|TrainingPack|ClassPass|Invoice $record, Action $action): void {
                $amount = Money::of((string) $data['amount'], self::priceOf($record)->currency);
                $refusal = $this->refusal($record, $amount);

                if ($refusal !== null) {
                    Refusals::halt($action, $refusal);
                }

                $reference = filled($data['reference'] ?? null) ? Payment::tidyReference((string) $data['reference']) : null;

                try {
                    $payment = $this->recordMoney(
                        $record,
                        $amount,
                        PaymentMethod::from((string) $data['method']),
                        $reference,
                        Branch::query()->findOrFail((int) $data['branch_id']),
                        CarbonImmutable::parse((string) $data['paid_on']),
                        app(CurrentStaff::class)->get(),
                    );
                } catch (PaymentRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $texted = $this->offersReceiptText() && ($data['text_receipt'] ?? false) === true && ReceiptText::send($payment);

                Notification::make()->success()->title($this->doneMessage($payment))->body($texted ? __('Receipt sent by SMS.') : null)->send();
            });
    }

    /**
     * "Monthly for Hana Girma: price 2,500.00 ETB, paid 1,000.00 ETB, still owed 1,500.00 ETB."
     */
    private static function moneySummaryOf(Membership|TrainingPack|ClassPass|Invoice $paidFor): string
    {
        $balance = Payment::balanceOf($paidFor);
        $dueNow = $paidFor instanceof Invoice ? $balance->balanceDue : PaymentAgreement::dueNowOn($paidFor);

        $summary = __(':plan for :name: price :price, paid :paid, still owed :owed.', [
            'plan' => match (true) {
                $paidFor instanceof TrainingPack => $paidFor->package?->name,
                $paidFor instanceof ClassPass => $paidFor->typeName(),
                $paidFor instanceof Invoice => __('Invoice :invoice', ['invoice' => $paidFor->label()]),
                default => $paidFor->plan?->name,
            },
            'name' => $paidFor->member?->full_name,
            'price' => self::priceOf($paidFor)->format(),
            'paid' => $balance->amountPaid->format(),
            'owed' => $balance->balanceDue->format(),
        ]);

        // Changed to another plan, it can have money left to give back (ADR 0078).
        if ($balance->leftToRefund->isPositive() && $paidFor instanceof Membership && $paidFor->changed_to_id !== null) {
            return $summary.' '.__('Left to give back after the change of plan: :amount.', ['amount' => $balance->leftToRefund->format()]);
        }

        // With parts agreed, what is due now is less than all that is owed (ADR 0077).
        return $dueNow->isLessThan($balance->balanceDue) ? $summary.' '.__('Due now, as agreed: :amount.', ['amount' => $dueNow->format()]) : $summary;
    }

    /**
     * Its price, or an invoice's total.
     */
    private static function priceOf(Membership|TrainingPack|ClassPass|Invoice $paidFor): Money
    {
        return $paidFor instanceof Invoice ? $paidFor->total : $paidFor->price;
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }

    private static function moreThanZero(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && Money::of($value)->isZero()) {
                $fail(__('The amount must be more than zero.'));
            }
        };
    }

    public static function notRecordedAlready(?PaymentMethod $method): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($method): void {
            $payment = $method !== null && is_string($value) ? Payment::recordedWithReference($method, $value) : null;

            if ($payment !== null) {
                $fail(__('This transaction number is already recorded, on receipt :receipt.', ['receipt' => $payment->receipt_number]));
            }
        };
    }

    private static function notInTheFuture(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (CarbonImmutable::parse((string) $value)->greaterThan(self::today())) {
                $fail(__('A payment can\'t be dated in the future.'));
            }
        };
    }

    private static function notInThePastUnlessAllowed(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (CarbonImmutable::parse((string) $value)->lessThan(self::today()) && Gate::denies('backdate', Payment::class)) {
                $fail(__('Only owners, managers and accountants can date a payment in the past.'));
            }
        };
    }
}

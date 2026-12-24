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
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Take a payment towards the membership, up to what is still due. With parts
 * agreed, what is due now is suggested (ADR 0077).
 */
class TakePaymentAction extends MoneyAction
{
    public static function getDefaultName(): ?string
    {
        return 'takePayment';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Take payment'))
            ->icon(Heroicon::OutlinedBanknotes)
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->visible(fn (Membership|TrainingPack|ClassPass|Invoice $record): bool => Gate::allows('create', Payment::class) && $record->cancelled_at === null);
    }

    protected function refusal(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount): ?PaymentRefused
    {
        return Payment::refusalToReceive($paidFor, $amount);
    }

    protected function recordMoney(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount, PaymentMethod $method, ?string $reference, Branch $branch, CarbonImmutable $paidOn, Staff $staff): Payment
    {
        return Payment::receive($paidFor, $amount, $method, $reference, $branch, $paidOn, $staff);
    }

    protected function suggestedAmount(Membership|TrainingPack|ClassPass|Invoice $paidFor): Money
    {
        return $paidFor instanceof Invoice ? Payment::balanceOf($paidFor)->balanceDue : PaymentAgreement::dueNowOn($paidFor);
    }

    protected function offersReceiptText(): bool
    {
        return true;
    }

    protected function doneMessage(Payment $payment): string
    {
        return "{$payment->amount->format()} received, receipt {$payment->receipt_number}.";
    }
}

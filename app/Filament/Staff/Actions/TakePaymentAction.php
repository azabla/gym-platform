<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Take a payment towards the membership, up to what is still due.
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
            ->visible(fn (Membership $record): bool => Gate::allows('create', Payment::class) && $record->cancelled_at === null);
    }

    protected function refusal(Membership $membership, Money $amount): ?PaymentRefused
    {
        return Payment::refusalToReceive($membership, $amount);
    }

    protected function recordMoney(Membership $membership, Money $amount, PaymentMethod $method, ?string $reference, Branch $branch, CarbonImmutable $paidOn, Staff $staff): Payment
    {
        return Payment::receive($membership, $amount, $method, $reference, $branch, $paidOn, $staff);
    }

    protected function suggestedAmount(Membership $membership): Money
    {
        return Payment::balanceOf($membership)->balanceDue;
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

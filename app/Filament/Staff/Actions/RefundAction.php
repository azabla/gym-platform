<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\Payment;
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
 * Give money back on a cancelled membership, up to what was paid, or on one
 * changed to another plan, up to what the change left (ADR 0078). Owners,
 * managers and accountants only.
 */
class RefundAction extends MoneyAction
{
    public static function getDefaultName(): ?string
    {
        return 'refund';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Refund'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->color('danger')
            ->visible(fn (Membership|TrainingPack|ClassPass|Invoice $record): bool => Gate::allows('refund', Payment::class)
                && ($record->cancelled_at !== null || Payment::balanceOf($record)->leftToRefund->isPositive()));
    }

    protected function refusal(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount): ?PaymentRefused
    {
        return Payment::refusalToRefund($paidFor, $amount);
    }

    protected function recordMoney(Membership|TrainingPack|ClassPass|Invoice $paidFor, Money $amount, PaymentMethod $method, ?string $reference, Branch $branch, CarbonImmutable $paidOn, Staff $staff): Payment
    {
        return Payment::refund($paidFor, $amount, $method, $reference, $branch, $paidOn, $staff);
    }

    protected function suggestedAmount(Membership|TrainingPack|ClassPass|Invoice $paidFor): Money
    {
        return Payment::balanceOf($paidFor)->leftToRefund;
    }

    protected function doneMessage(Payment $payment): string
    {
        return "{$payment->amount->format()} refunded, receipt {$payment->receipt_number}.";
    }
}

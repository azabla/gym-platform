<?php

namespace App\Listeners;

use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;

/**
 * Rewards the member who sent a friend once the friend's first real plan is
 * paid in full (ADR 0076), at the desk, in parts, through Chapa or with
 * credit from the plan it was changed from (ADR 0078). Billing
 * only announces the payment, and Memberships only gives the code: whether
 * anything is still owed is put together here.
 */
final class RewardReferrals
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function handle(PaymentRecorded $event): void
    {
        $payment = $event->payment;

        if ($payment->type !== PaymentType::Payment || $payment->method->isBroughtIn() || $payment->membership_id === null) {
            return;
        }

        $this->currentOrganization->run(Organization::query()->findOrFail($payment->organization_id), function () use ($payment): void {
            $membership = $payment->membership()->firstOrFail();

            if (! Payment::balanceOf($membership)->balanceDue->isPositive()) {
                Referrals::reward($membership);
            }
        });
    }
}

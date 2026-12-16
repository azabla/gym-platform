<?php

namespace App\Http\Resources\V1\Me;

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Memberships\Models\Plan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment link of the signed-in member, for the members app: what it asks
 * for, the plan when they are buying one (its membership_id is the new
 * membership once paid), or the training package and trainer when buying
 * training (its training_pack_id is the new training once paid; ADR 0053),
 * or the class pass type when buying a pass (its class_pass_id is the new
 * pass once paid; ADR 0057), or the invoice it pays (ADR 0071),
 * where it stands, and its receipt once paid. The checkout URL is shown
 * only while the link is open.
 *
 * @mixin PaymentLink
 */
class MyPaymentLinkResource extends JsonResource
{
    /** The relations the response shows. */
    public const RELATIONS = ['payment', 'plan', 'promoCode', 'trainingPackage', 'trainer.user', 'classPassType'];

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'amount' => $this->amount,
            'list_amount' => $this->list_amount,
            'promo_code' => $this->whenLoaded('promoCode', fn () => $this->promoCode?->code),
            'checkout_url' => $this->status === PaymentLinkStatus::Pending ? $this->checkout_url : null,
            'return_url' => $this->status === PaymentLinkStatus::Pending ? route('payments.returned') : null,
            'membership_id' => $this->membership_id,
            'plan' => $this->whenLoaded('plan', fn (Plan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
            ]),
            'training_pack_id' => $this->training_pack_id,
            'training_package' => $this->training_package_id === null ? null : $this->whenLoaded('trainingPackage', fn () => [
                'id' => $this->training_package_id,
                'name' => (string) $this->trainingPackage?->name,
            ]),
            'trainer' => $this->trainer_staff_id === null ? null : $this->whenLoaded('trainer', fn () => [
                'id' => $this->trainer_staff_id,
                'name' => (string) $this->trainer?->user?->name,
            ]),
            'class_pass_id' => $this->class_pass_id,
            'class_pass_type' => $this->class_pass_type_id === null ? null : $this->whenLoaded('classPassType', fn () => [
                'id' => $this->class_pass_type_id,
                'name' => (string) $this->classPassType?->name,
            ]),
            'invoice_id' => $this->invoice_id,
            'created_at' => $this->created_at?->toIso8601String(),
            'settled_at' => $this->settled_at?->toIso8601String(),
            'payment' => $this->whenLoaded('payment', fn (Payment $payment) => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'paid_on' => $payment->paid_on->toDateString(),
            ]),
        ];
    }
}

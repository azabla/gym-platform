<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment link: what it asks for, from which member, for which membership
 * or training, or for which plan or training they are buying (ADR 0013,
 * ADR 0053), and where it stands. The checkout URL is shown only while the link is open, so a paid
 * or cancelled link isn't shared again.
 *
 * @mixin PaymentLink
 */
class PaymentLinkResource extends JsonResource
{
    /**
     * The relations a payment link response shows. The membership's freezes
     * give its status without a query per link.
     */
    private const RELATIONS = ['branch', 'member', 'plan', 'membership.plan', 'membership.freezes', 'trainingPack.package', 'trainingPackage', 'trainer.user', 'classPass', 'classPassType', 'invoice', 'createdBy.user', 'cancelledBy.user', 'refundedBy.user', 'payment'];

    /**
     * Load everything a payment link response shows: the relations above and
     * the balance of the membership as it is now.
     */
    public static function loadDetails(PaymentLink ...$paymentLinks): void
    {
        (new Collection($paymentLinks))->load(self::RELATIONS);

        MembershipResource::attachBalances(...array_values(array_filter(
            array_map(fn (PaymentLink $paymentLink): ?Membership => $paymentLink->membership, $paymentLinks),
        )));
    }

    /**
     * Transform the resource into an array, once loadDetails() ran.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'amount' => $this->amount,
            'checkout_url' => $this->status === PaymentLinkStatus::Pending ? $this->checkout_url : null,
            'tx_ref' => $this->tx_ref,
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'member' => $this->whenLoaded('member', fn (Member $member) => [
                'id' => $member->id,
                'full_name' => $member->full_name,
                'phone' => $member->phone,
            ]),
            'plan' => $this->whenLoaded('plan', fn (Plan $plan) => [
                'id' => $plan->id,
                'name' => $plan->name,
            ]),
            'membership' => $this->membership_id === null ? null : new MembershipResource($this->whenLoaded('membership')),
            'training_pack' => $this->training_pack_id === null ? null : ['id' => $this->training_pack_id, 'package' => (string) $this->trainingPack?->package?->name],
            'training_package' => $this->training_package_id === null ? null : ['id' => $this->training_package_id, 'name' => (string) $this->trainingPackage?->name],
            'trainer' => $this->trainer_staff_id === null ? null : ['id' => $this->trainer_staff_id, 'name' => (string) $this->trainer?->user?->name],
            'class_pass' => $this->class_pass_id === null ? null : ['id' => $this->class_pass_id, 'name' => (string) $this->classPass?->typeName()],
            'class_pass_type' => $this->class_pass_type_id === null ? null : ['id' => $this->class_pass_type_id, 'name' => (string) $this->classPassType?->name],
            'invoice' => $this->invoice_id === null ? null : ['id' => $this->invoice_id, 'number' => $this->invoice?->label()],
            'created_by' => $this->whenLoaded('createdBy', fn (Staff $staff) => $this->staffMember($staff)),
            'created_at' => $this->created_at?->toIso8601String(),
            'cancellation' => $this->cancelled_at === null ? null : [
                'cancelled_at' => $this->cancelled_at->toIso8601String(),
                'cancelled_by' => $this->whenLoaded('cancelledBy', fn (Staff $staff) => $this->staffMember($staff)),
            ],
            'settled_at' => $this->settled_at?->toIso8601String(),
            'chapa_reference' => $this->chapa_reference,
            'payment' => $this->whenLoaded('payment', fn (Payment $payment) => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'paid_on' => $payment->paid_on->toDateString(),
            ]),
            'refund' => $this->refunded_at === null ? null : [
                'refunded_at' => $this->refunded_at->toIso8601String(),
                'refunded_by' => $this->whenLoaded('refundedBy', fn (Staff $staff) => $this->staffMember($staff)),
                'note' => $this->refund_note,
            ],
            'sms_sent_at' => $this->sms_sent_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, name: string}
     */
    private function staffMember(Staff $staff): array
    {
        return [
            'id' => $staff->id,
            'name' => $staff->user->name,
        ];
    }
}

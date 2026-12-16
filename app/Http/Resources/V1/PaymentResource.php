<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Models\TrainingPack;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment or a refund, with everything a printed receipt shows.
 *
 * @mixin Payment
 */
class PaymentResource extends JsonResource
{
    /**
     * The relations a receipt shows. Without them, it leaves out the branch,
     * the member, the membership or training paid for, and who received or
     * voided the money. The membership's freezes give its status without a
     * query per receipt.
     */
    private const RELATIONS = ['branch', 'member', 'membership.plan', 'membership.member', 'membership.freezes', 'trainingPack.package', 'classPass.passType', 'invoice', 'shopSale', 'receivedBy.user', 'voidedBy.user'];

    /**
     * Load everything a receipt shows: the relations above and the balance of
     * the membership as it is now. One query per relation, however many payments.
     */
    public static function loadDetails(Payment ...$payments): void
    {
        (new Collection($payments))->load(self::RELATIONS);

        MembershipResource::attachBalances(
            ...array_values(array_filter(array_map(fn (Payment $payment): ?Membership => $payment->membership, $payments))),
        );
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
            'receipt_number' => $this->receipt_number,
            'type' => $this->type,
            'amount' => $this->amount,
            'method' => $this->method,
            'reference' => $this->reference,
            'paid_on' => $this->paid_on->toDateString(),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'member' => $this->whenLoaded('member', fn (Member $member) => [
                'id' => $member->id,
                'full_name' => $member->full_name,
                'phone' => $member->phone,
            ]),
            'membership' => $this->membership_id === null ? null : new MembershipResource($this->whenLoaded('membership')),
            'training_pack' => $this->training_pack_id === null ? null : $this->whenLoaded('trainingPack', fn (TrainingPack $pack) => [
                'id' => $pack->id,
                'package' => ['id' => $pack->training_package_id, 'name' => (string) $pack->package?->name],
            ]),
            'class_pass' => $this->class_pass_id === null ? null : ['id' => $this->class_pass_id, 'name' => (string) $this->classPass?->typeName()],
            'invoice' => $this->invoice_id === null ? null : ['id' => $this->invoice_id, 'number' => $this->invoice?->label()],
            'shop_sale' => $this->shop_sale_id === null ? null : ['id' => $this->shop_sale_id, 'number' => $this->shopSale?->label()],
            'received_by' => $this->whenLoaded('receivedBy', fn (Staff $staff) => $this->staffMember($staff)),
            'recorded_at' => $this->created_at?->toIso8601String(),
            'void' => $this->voided_at === null ? null : [
                'voided_at' => $this->voided_at->toIso8601String(),
                'voided_by' => $this->whenLoaded('voidedBy', fn (Staff $staff) => $this->staffMember($staff)),
                'reason' => $this->void_reason,
            ],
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

<?php

namespace App\Http\Resources\V1\Me;

use App\Domains\Billing\Models\Payment;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Training\Models\TrainingPack;
use App\Http\Resources\V1\BranchResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the signed-in member's receipts, a payment or a refund, for the
 * members app. It shows whether the receipt was voided, but not why, nor
 * which staff member took or voided the money.
 *
 * @mixin Payment
 */
class MyPaymentResource extends JsonResource
{
    /**
     * The relations the response shows.
     */
    public const RELATIONS = ['branch', 'membership.plan', 'trainingPack.package', 'classPass', 'invoice', 'shopSale'];

    /**
     * Transform the resource into an array, with the relations above loaded.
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
            'membership' => $this->membership_id === null ? null : $this->whenLoaded('membership', fn (Membership $membership) => [
                'id' => $membership->id,
                'plan' => [
                    'id' => $membership->plan->id,
                    'name' => $membership->plan->name,
                ],
            ]),
            'training_pack' => $this->training_pack_id === null ? null : $this->whenLoaded('trainingPack', fn (TrainingPack $pack) => [
                'id' => $pack->id,
                'package' => ['id' => $pack->training_package_id, 'name' => (string) $pack->package?->name],
            ]),
            'class_pass' => $this->class_pass_id === null ? null : ['id' => $this->class_pass_id, 'name' => (string) $this->classPass?->typeName()],
            'invoice' => $this->invoice_id === null ? null : ['id' => $this->invoice_id, 'number' => $this->invoice?->label()],
            'shop_sale' => $this->shop_sale_id === null ? null : ['id' => $this->shop_sale_id, 'number' => $this->shopSale?->label()],
            'voided' => $this->voided_at !== null,
        ];
    }
}

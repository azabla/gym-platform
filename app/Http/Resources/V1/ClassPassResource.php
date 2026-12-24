<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member's class pass, for the staff app (ADR 0057): the member, pass type
 * and what it covers, the branch, its days and classes, and from Billing
 * what is paid and owed.
 *
 * @mixin ClassPass
 */
class ClassPassResource extends JsonResource
{
    /**
     * Load everything the response shows, one query a relation however many
     * passes. Lists count the classes in their query (withClassCounts()).
     */
    public static function loadDetails(ClassPass ...$passes): void
    {
        (new Collection($passes))->load(['member', 'passType.classTypes', 'branch']);

        $balances = Payment::balancesOfClassPasses($passes);

        foreach ($passes as $pass) {
            $pass->setRelation('balance', $balances[$pass->id]);
        }

        AgreedParts::attachTo(...$passes);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $coversEveryClass = $this->passType === null || $this->passType->covers_every_class;

        return [
            'id' => $this->id,
            'member' => ['id' => $this->member_id, 'full_name' => (string) $this->member?->full_name, 'phone' => (string) $this->member?->phone],
            'pass_type' => ['id' => $this->class_pass_type_id, 'name' => $this->typeName()],
            'covers_every_class' => $coversEveryClass,
            'class_types' => $coversEveryClass ? [] : $this->passType->classTypes->sortBy('name')->map(fn (ClassType $classType): array => ['id' => $classType->id, 'name' => $classType->name])->values()->all(),
            'branch' => new BranchResource($this->whenLoaded('branch')),
            'status' => $this->statusOn(app(CurrentOrganization::class)->get()->today()),
            'starts_on' => $this->starts_on->toDateString(),
            'ends_on' => $this->ends_on->toDateString(),
            'classes' => [
                'count' => $this->classes_count,
                'used' => $this->classesUsed(),
                'booked' => $this->classesHeld(),
                'left_to_book' => $this->classesLeftToBook(),
            ],
            'sold_in_app' => $this->sold_in_app,
            'price' => $this->price,
            'list_price' => $this->list_price,
            'discount_reason' => $this->discount_reason,
            'amount_paid' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->amountPaid),
            'balance_due' => $this->whenLoaded('balance', fn (MembershipBalance $balance) => $balance->balanceDue),
            // What the member agreed to pay in parts (ADR 0077).
            'due_now' => $this->when($this->relationLoaded('agreementStanding'), fn (): ?Money => AgreedParts::dueNowOn($this->resource)),
            'parts' => $this->when($this->relationLoaded('agreementStanding'), fn (): array => AgreedParts::of($this->resource)),
            'agreement' => $this->when($this->relationLoaded('agreementStanding'), fn (): ?array => AgreedParts::agreementOn($this->resource)),
            'cancelled' => $this->cancelled_at === null ? null : ['at' => $this->cancelled_at->toIso8601String(), 'reason' => $this->cancel_reason],
        ];
    }
}

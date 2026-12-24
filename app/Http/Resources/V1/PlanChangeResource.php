<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a change of plan comes to before it is made (ADR 0078).
 *
 * @mixin PlanChange
 */
class PlanChangeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $timezone = app(CurrentOrganization::class)->get()->timezone;
        $placesLost = (new Collection($this->places->lost))->load(['groupClass.classType', 'groupClass.branch']);

        return [
            'membership_id' => $this->membership->id,
            'plan' => [
                'id' => $this->plan->id,
                'name' => $this->plan->name,
            ],
            'starts_on' => $this->startsOn->toDateString(),
            'ends_on' => $this->endsOn->toDateString(),
            'list_price' => $this->plan->price,
            'price' => $this->price,
            // The part of the old one not used, from today on, and what it is worth.
            'unused' => [
                'days' => $this->unused->days,
                'days_left' => $this->unused->daysLeft,
                'visits' => $this->unused->visits,
                'visits_left' => $this->unused->visitsLeft,
                'value' => $this->unused->value,
            ],
            // What comes off the new price, already paid on the old one.
            'credit' => $this->moved,
            'to_pay' => $this->toPay,
            'left_to_refund' => $this->leftToRefund,
            'still_owed' => $this->stillOwed,
            // Whether this staff member may make it: an owner or manager must when money is left to refund.
            'can_make' => $this->mayBeMadeBy(app(CurrentStaff::class)->get()),
            'memberships_moved' => $this->queuedAfterIt(),
            // Booked classes the new plan doesn't include, whose places are cancelled.
            'places_cancelled' => $placesLost->map(fn (ClassBooking $booking): array => [
                'class_id' => $booking->group_class_id,
                'class_type' => ['id' => $booking->groupClass?->class_type_id, 'name' => (string) $booking->groupClass?->classType?->name],
                'branch' => ['id' => $booking->groupClass?->branch_id, 'name' => (string) $booking->groupClass?->branch?->name],
                'starts_at' => $booking->groupClass?->starts_at->setTimezone($timezone)->toIso8601String(),
            ])->values()->all(),
        ];
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Changes\PlanChange;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Payment;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Memberships\ChangePlanRequest;
use App\Http\Requests\Api\V1\Memberships\QuotePlanChangeRequest;
use App\Http\Resources\V1\MembershipResource;
use App\Http\Resources\V1\PlanChangeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Changing a member's plan partway through in the staff app (ADR 0078), as
 * in the panel: what it comes to first, then making it. What the rules
 * refuse is a 422.
 */
class PlanChangeController extends Controller
{
    /**
     * What changing the membership to the plan today comes to, for the staff
     * member to confirm. Nothing is changed.
     */
    public function show(QuotePlanChangeRequest $request, Membership $membership): PlanChangeResource
    {
        return new PlanChangeResource($request->quote());
    }

    /**
     * Change the membership to the plan today, moving what was paid and not
     * used to it, and take a payment towards the rest if one is sent. One
     * that leaves money to give back needs an owner or manager, who then
     * refunds it on the old membership. Responds with the new membership.
     */
    public function store(ChangePlanRequest $request, Membership $membership, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        $staff = $currentStaff->get();
        $today = $currentOrganization->get()->today();

        $new = DB::transaction(function () use ($request, $membership, $staff, $today): Membership {
            $new = PlanChange::make($membership, $request->plan(), $request->discount() ?? $request->priceChoice(), $staff, $today);

            if ($request->takesAPayment()) {
                Payment::receive($new, $request->amount(), $request->paymentMethod() ?? PaymentMethod::Cash, $request->reference(), $request->branch(), $today, $staff);
            }

            return $new;
        });

        MembershipResource::loadDetails($new);

        return (new MembershipResource($new))->response()->setStatusCode(Response::HTTP_CREATED);
    }
}

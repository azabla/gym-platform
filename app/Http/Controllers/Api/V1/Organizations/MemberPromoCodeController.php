<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PromoCodes\GivePromoCodeRequest;
use App\Http\Resources\V1\PromoCodeResource;
use Illuminate\Http\JsonResponse;

class MemberPromoCodeController extends Controller
{
    /**
     * Give the member a promo code of their own (ADR 0061): used once, by
     * them only, ending after the gym's days (30 at first) unless ends_on says otherwise, covering
     * plans, training and class passes unless told not to. The member is
     * told the code.
     */
    public function store(GivePromoCodeRequest $request, Member $member, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        $promoCode = PromoCode::giveTo(
            $member,
            $request->string('discount')->toString(),
            $currentStaff->get(),
            $currentOrganization->get()->today(),
            endsOn: $request->endsOn(),
            coversPlans: $request->boolean('covers_plans', true),
            training: $request->boolean('covers_training', true) ? Coverage::All : Coverage::None,
            classPasses: $request->boolean('covers_class_passes', true) ? Coverage::All : Coverage::None,
            note: $request->filled('note') ? $request->string('note')->toString() : null,
            offer: $request->filled('offer') ? $request->string('offer')->toString() : null,
        );

        return (new PromoCodeResource($promoCode->load(['plans', 'member'])))->response()->setStatusCode(201);
    }
}

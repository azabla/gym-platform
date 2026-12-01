<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PromoCodes\GiveOfferRequest;
use App\Http\Resources\V1\PromoCodeResource;
use Illuminate\Http\JsonResponse;

class PromoCodeOfferController extends Controller
{
    /**
     * Give one offer to many members (ADR 0062): each their own promo code
     * on the same terms, under the offer's name, and each told theirs. Up
     * to 500 at once. Members who are archived, being erased, at branches
     * the staff member doesn't work at, or not of this gym are skipped.
     */
    public function store(GiveOfferRequest $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        $members = $request->members();
        $result = PromoCode::giveToEach(
            $members,
            $request->string('offer')->toString(),
            $request->string('discount')->toString(),
            $currentStaff->get(),
            $currentOrganization->get()->today(),
            endsOn: $request->endsOn(),
            coversPlans: $request->boolean('covers_plans', true),
            training: $request->boolean('covers_training', true) ? Coverage::All : Coverage::None,
            classPasses: $request->boolean('covers_class_passes', true) ? Coverage::All : Coverage::None,
            note: $request->filled('note') ? $request->string('note')->toString() : null,
        );

        $skipped = $result['skipped'] + count((array) $request->input('member_ids', [])) - count($members);

        return response()->json([
            'given' => count($result['given']),
            'skipped' => $skipped,
            'data' => PromoCodeResource::collection(collect($result['given'])->each(fn (PromoCode $promoCode) => $promoCode->load('member'))),
        ], 201);
    }
}

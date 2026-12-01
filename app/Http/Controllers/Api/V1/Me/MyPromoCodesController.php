<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Members\CurrentMember;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

class MyPromoCodesController extends Controller
{
    /**
     * The promo codes the gym gave the member alone that they can still use
     * (ADR 0061): not used, archived or ended, soonest ending first, with
     * what each takes off and covers. Type one as `promo_code` when buying.
     */
    public function index(CurrentMember $currentMember, CurrentOrganization $currentOrganization): JsonResponse
    {
        $member = $currentMember->get();
        $today = $currentOrganization->get()->today();

        $codes = PromoCode::query()
            ->where('member_id', $member->id)
            ->withUsesCount()
            ->orderBy('ends_on')
            ->orderBy('id')
            ->get()
            ->filter(fn (PromoCode $promoCode): bool => $promoCode->refusalFor($member, $today) === null);

        return response()->json(['data' => $codes->map(fn (PromoCode $promoCode): array => [
            'id' => $promoCode->id,
            'code' => $promoCode->code,
            'discount' => $promoCode->discount,
            'starts_on' => $promoCode->starts_on?->toDateString(),
            'ends_on' => $promoCode->ends_on?->toDateString(),
            'covers_plans' => $promoCode->covers_plans,
            'training_cover' => $promoCode->training_cover,
            'class_passes_cover' => $promoCode->class_passes_cover,
        ])->values()->all()]);
    }
}

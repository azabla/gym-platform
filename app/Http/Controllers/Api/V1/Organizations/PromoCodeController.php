<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PromoCodes\StorePromoCodeRequest;
use App\Http\Requests\Api\V1\PromoCodes\UpdatePromoCodeRequest;
use App\Http\Resources\V1\PromoCodeResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class PromoCodeController extends Controller
{
    /**
     * The gym's promo codes, archived ones included, newest first, each with
     * how many times it has been used. ?for_member= narrows to the codes
     * given to that member (ADR 0061), ?offer= to an offer's (ADR 0062).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', PromoCode::class);

        $promoCodes = PromoCode::query()->withTrashed()->with(['plans', 'member'])->withUsesCount()
            ->when($request->filled('for_member'), fn (Builder $query): Builder => $query->where('member_id', $request->integer('for_member')))
            ->when($request->filled('offer'), fn (Builder $query): Builder => $query->where('offer', $request->string('offer')->toString()))
            ->latest('id')
            ->get();
        PromoCodeResource::attachSales(...$promoCodes->all());

        return PromoCodeResource::collection($promoCodes);
    }

    /**
     * Create a code, for every plan unless plans are chosen.
     */
    public function store(StorePromoCodeRequest $request, CurrentStaff $currentStaff): PromoCodeResource
    {
        $promoCode = DB::transaction(function () use ($request, $currentStaff): PromoCode {
            $promoCode = new PromoCode($request->codeDetails());
            $promoCode->organization()->associate($currentStaff->get()->organization_id);
            $promoCode->createdBy()->associate($currentStaff->get());
            $promoCode->save();
            $this->applyChosenPlans($promoCode, $request);

            return $promoCode;
        });

        return new PromoCodeResource($promoCode->load('plans'));
    }

    /**
     * One promo code of the gym, archived or not.
     */
    public function show(PromoCode $promoCode): PromoCodeResource
    {
        Gate::authorize('view', $promoCode);

        PromoCodeResource::attachSales($promoCode);

        return new PromoCodeResource($promoCode->load('plans'));
    }

    /**
     * Change the details that are sent. Memberships already sold with the
     * code keep their price.
     */
    public function update(UpdatePromoCodeRequest $request, PromoCode $promoCode): PromoCodeResource
    {
        DB::transaction(function () use ($request, $promoCode): void {
            $promoCode->update($request->codeDetails());
            $this->applyChosenPlans($promoCode, $request);
        });

        return new PromoCodeResource($promoCode->load('plans'));
    }

    /**
     * Archive the code, so it can't be used any more. Memberships sold with
     * it keep their price.
     */
    public function archive(PromoCode $promoCode): PromoCodeResource
    {
        Gate::authorize('delete', $promoCode);

        $promoCode->delete();

        return new PromoCodeResource($promoCode->load('plans'));
    }

    /**
     * Bring an archived code back, so it can be used again within its limits.
     */
    public function restore(PromoCode $promoCode): PromoCodeResource
    {
        Gate::authorize('restore', $promoCode);

        $promoCode->restore();

        return new PromoCodeResource($promoCode->load('plans'));
    }

    private function applyChosenPlans(PromoCode $promoCode, StorePromoCodeRequest $request): void
    {
        $coverage = $request->coverage();

        if ($coverage['covers_plans'] !== null) {
            $promoCode->forceFill(['covers_plans' => $coverage['covers_plans']])->save();
        }

        if ($coverage['training'] !== null) {
            $promoCode->coverTraining(...$coverage['training']);
        }

        if ($coverage['class_passes'] !== null) {
            $promoCode->coverClassPasses(...$coverage['class_passes']);
        }

        if (! $request->choosesPlans()) {
            return;
        }

        $plans = $request->chosenPlans();

        if ($plans === null) {
            $promoCode->makeAvailableForAllPlans();
        } else {
            $promoCode->makeAvailableOnlyFor(...$plans);
        }
    }
}

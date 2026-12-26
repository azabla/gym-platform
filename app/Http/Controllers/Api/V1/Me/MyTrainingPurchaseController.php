<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Members\CurrentMember;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Training\Models\TrainingPackage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Concerns\AppPricing;
use App\Http\Requests\Api\V1\Me\BuyTrainingRequest;
use App\Http\Resources\V1\Me\MyPaymentLinkResource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Buying personal training in the members app (ADR 0053): the packages on
 * sale with the trainers at each branch, and a Chapa link to buy one.
 */
class MyTrainingPurchaseController extends Controller
{
    /**
     * The gym's training packages, cheapest first, each with the branches it
     * is sold at and the trainers there; can_buy is false while the gym
     * doesn't take online payments. None are listed once the gym's platform
     * plan doesn't include training (ADR 0081).
     */
    public function index(Request $request, CurrentMember $currentMember, Packages $packages): JsonResponse
    {
        $member = $currentMember->get();
        $today = $member->organization->today();
        $promoCode = AppPricing::codeFrom($request, $member, $today);
        $isOnSale = $packages->includes(Feature::Training);
        $branches = Branch::query()->orderBy('name')->get();
        $trainers = Staff::query()->where('role', StaffRole::Trainer)->with(['user', 'branches'])->get()->sortBy(fn (Staff $staff): string => (string) $staff->user?->name);
        $trainersAt = $branches->mapWithKeys(fn (Branch $branch): array => [$branch->id => $trainers
            ->filter(fn (Staff $staff): bool => $staff->works_at_all_branches || $staff->branches->contains($branch))
            ->map(fn (Staff $staff): array => ['id' => $staff->id, 'name' => (string) $staff->user?->name])
            ->values()
            ->all()]);

        return response()->json([
            'can_buy' => $isOnSale && ChapaAccount::takesNewPayments(),
            'data' => (! $isOnSale ? collect() : TrainingPackage::query()->with('branches')->orderBy('price_minor')->get())->map(fn (TrainingPackage $package): array => [
                'id' => $package->id,
                'name' => $package->name,
                'description' => $package->description,
                'sessions_count' => $package->sessions_count,
                'valid_days' => $package->valid_days,
                'price' => $package->price,
                'price_per_session' => $package->pricePerSession(),
                ...AppPricing::fieldsFor($member, self::saleOf($package), $today, $promoCode),
                'branches' => ($package->available_at_all_branches ? $branches : $branches->whereIn('id', $package->branches->modelKeys()))
                    ->values()
                    ->map(fn (Branch $branch): array => ['id' => $branch->id, 'name' => $branch->name, 'trainers' => $trainersAt[$branch->id] ?? []])
                    ->all(),
            ])->all(),
        ]);
    }

    /**
     * Start buying the package at the branch with the trainer: a Chapa link
     * for its price. The training is created once Chapa confirms the payment,
     * from that day. Asking again for the same gives the same open link;
     * anything else cancels the unpaid purchase, plan or training.
     */
    public function store(BuyTrainingRequest $request): JsonResponse
    {
        $openPurchase = $request->openPurchase();
        $branch = $request->branch();
        $trainer = $request->trainer();

        if ($branch === null || $trainer === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $member = $request->member();
        $today = $member->organization->today();
        $promoCode = AppPricing::codeFrom($request, $member, $today);
        $choice = AppPricing::choiceFor($member, self::saleOf($request->package()), $today, $promoCode);

        if (! $choice->price->isPositive()) {
            throw ValidationException::withMessages(['promo_code' => 'With this discount the training is free. Get it at the desk.']);
        }

        if ($openPurchase !== null && $openPurchase->training_package_id === $request->package()->id && $openPurchase->trainer_staff_id === $trainer->id
            && $openPurchase->branch_id === $branch->id && $openPurchase->amount->equals($choice->price) && $openPurchase->promo_code_id === $choice->promoCode?->id) {
            return $this->answer($openPurchase);
        }

        $openPurchase?->cancelForAnotherPlan();

        try {
            $paymentLink = PaymentLink::openToBuyTraining($member, $request->package(), $trainer, $branch, $request->chapaAccount(), route('api.v1.chapa.callback'), $choice);
        } catch (UniqueConstraintViolationException) {
            // A second tap opened the link first; a member buys one plan or training at a time.
            return $this->answer(PaymentLink::query()->whereBelongsTo($request->member())->purchases()->pending()->sole());
        }

        return $this->answer($paymentLink)->setStatusCode(Response::HTTP_CREATED);
    }

    private static function saleOf(TrainingPackage $package): Sale
    {
        return new Sale(SaleKind::Training, $package->id, $package->name, $package->price);
    }

    private function answer(PaymentLink $paymentLink): JsonResponse
    {
        return (new MyPaymentLinkResource($paymentLink->load(MyPaymentLinkResource::RELATIONS)))->response();
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Training\Models\TrainingPackage;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Me\BuyTrainingRequest;
use App\Http\Resources\V1\Me\MyPaymentLinkResource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * Buying personal training in the members app (ADR 0053): the packages on
 * sale with the trainers at each branch, and a Chapa link to buy one.
 */
class MyTrainingPurchaseController extends Controller
{
    /**
     * The gym's training packages, cheapest first, each with the branches it
     * is sold at and the trainers there; can_buy is false while the gym
     * doesn't take online payments.
     */
    public function index(): JsonResponse
    {
        $branches = Branch::query()->orderBy('name')->get();
        $trainers = Staff::query()->where('role', StaffRole::Trainer)->with(['user', 'branches'])->get()->sortBy(fn (Staff $staff): string => (string) $staff->user?->name);
        $trainersAt = $branches->mapWithKeys(fn (Branch $branch): array => [$branch->id => $trainers
            ->filter(fn (Staff $staff): bool => $staff->works_at_all_branches || $staff->branches->contains($branch))
            ->map(fn (Staff $staff): array => ['id' => $staff->id, 'name' => (string) $staff->user?->name])
            ->values()
            ->all()]);

        return response()->json([
            'can_buy' => ChapaAccount::query()->exists(),
            'data' => TrainingPackage::query()->with('branches')->orderBy('price_minor')->get()->map(fn (TrainingPackage $package): array => [
                'id' => $package->id,
                'name' => $package->name,
                'description' => $package->description,
                'sessions_count' => $package->sessions_count,
                'valid_days' => $package->valid_days,
                'price' => $package->price,
                'price_per_session' => $package->pricePerSession(),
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

        if ($openPurchase !== null && $openPurchase->training_package_id === $request->package()->id && $openPurchase->trainer_staff_id === $trainer->id && $openPurchase->branch_id === $branch->id) {
            return $this->answer($openPurchase);
        }

        $openPurchase?->cancelForAnotherPlan();

        try {
            $paymentLink = PaymentLink::openToBuyTraining($request->member(), $request->package(), $trainer, $branch, $request->chapaAccount(), route('api.v1.chapa.callback'));
        } catch (UniqueConstraintViolationException) {
            // A second tap opened the link first; a member buys one plan or training at a time.
            return $this->answer(PaymentLink::query()->whereBelongsTo($request->member())->purchases()->pending()->sole());
        }

        return $this->answer($paymentLink)->setStatusCode(Response::HTTP_CREATED);
    }

    private function answer(PaymentLink $paymentLink): JsonResponse
    {
        return (new MyPaymentLinkResource($paymentLink->load(MyPaymentLinkResource::RELATIONS)))->response();
    }
}

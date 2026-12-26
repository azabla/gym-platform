<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Members\CurrentMember;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Concerns\AppPricing;
use App\Http\Requests\Api\V1\Me\BuyClassPassRequest;
use App\Http\Requests\Api\V1\Me\PayMyClassPassRequest;
use App\Http\Resources\V1\AgreedParts;
use App\Http\Resources\V1\Me\MyPaymentLinkResource;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Class passes in the members app (ADR 0057): the passes on sale, buying one
 * through Chapa, the member's own passes, and paying what is owed on one.
 */
class MyClassPassesController extends Controller
{
    /**
     * The gym's class passes on sale, cheapest first, each with the classes
     * it covers and the branches it is sold at; can_buy is false while the
     * gym doesn't take online payments. None are listed once the gym's
     * platform plan doesn't include classes (ADR 0081).
     */
    public function types(Request $request, CurrentMember $currentMember, Packages $packages): JsonResponse
    {
        $member = $currentMember->get();
        $today = $member->organization->today();
        $promoCode = AppPricing::codeFrom($request, $member, $today);
        $isOnSale = $packages->includes(Feature::Classes);
        $branches = Branch::query()->orderBy('name')->get();

        return response()->json([
            'can_buy' => $isOnSale && ChapaAccount::takesNewPayments(),
            'data' => (! $isOnSale ? collect() : ClassPassType::query()->with(['branches', 'classTypes'])->orderBy('price_minor')->get())->map(fn (ClassPassType $passType): array => [
                'id' => $passType->id,
                'name' => $passType->name,
                'description' => $passType->description,
                'classes_count' => $passType->classes_count,
                'valid_days' => $passType->valid_days,
                'price' => $passType->price,
                'price_per_class' => $passType->pricePerClass(),
                ...AppPricing::fieldsFor($member, self::saleOf($passType), $today, $promoCode),
                'covers_every_class' => $passType->covers_every_class,
                'class_types' => $passType->covers_every_class ? [] : $passType->classTypes->sortBy('name')->map(fn (ClassType $classType): array => ['id' => $classType->id, 'name' => $classType->name])->values()->all(),
                'branches' => ($passType->available_at_all_branches ? $branches : $branches->whereIn('id', $passType->branches->modelKeys()))
                    ->values()
                    ->map(fn (Branch $branch): array => ['id' => $branch->id, 'name' => $branch->name])
                    ->all(),
            ])->all(),
        ]);
    }

    /**
     * Start buying the pass at the branch: a Chapa link for its price. The
     * pass is created once Chapa confirms the payment, from that day. Asking
     * again for the same gives the same open link; anything else cancels the
     * unpaid purchase, plan, training or pass.
     */
    public function buy(BuyClassPassRequest $request): JsonResponse
    {
        $openPurchase = $request->openPurchase();
        $branch = $request->branch();

        if ($branch === null) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $member = $request->member();
        $today = $member->organization->today();
        $promoCode = AppPricing::codeFrom($request, $member, $today);
        $choice = AppPricing::choiceFor($member, self::saleOf($request->passType()), $today, $promoCode);

        if (! $choice->price->isPositive()) {
            throw ValidationException::withMessages(['promo_code' => 'With this discount the class pass is free. Get it at the desk.']);
        }

        if ($openPurchase !== null && $openPurchase->class_pass_type_id === $request->passType()->id && $openPurchase->branch_id === $branch->id
            && $openPurchase->amount->equals($choice->price) && $openPurchase->promo_code_id === $choice->promoCode?->id) {
            return $this->answer($openPurchase);
        }

        $openPurchase?->cancelForAnotherPlan();

        try {
            $paymentLink = PaymentLink::openToBuyClassPass($member, $request->passType(), $branch, $request->chapaAccount(), route('api.v1.chapa.callback'), $choice);
        } catch (UniqueConstraintViolationException) {
            // A second tap opened the link first; a member buys one thing at a time.
            return $this->answer(PaymentLink::query()->whereBelongsTo($request->member())->purchases()->pending()->sole());
        }

        return $this->answer($paymentLink)->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * The member's class passes, newest first, with the classes left, where
     * each stands today, what is still owed and the parts agreed.
     */
    public function index(CurrentMember $currentMember, CurrentOrganization $currentOrganization): JsonResponse
    {
        $today = $currentOrganization->get()->today();
        $passes = ClassPass::query()->where('member_id', $currentMember->get()->id)->withClassCounts()->with(['passType.classTypes', 'branch'])->latest('starts_on')->latest('id')->get();
        $balances = Payment::balancesOfClassPasses($passes->all());
        AgreedParts::attachTo(...$passes->all());

        return response()->json(['data' => $passes->map(fn (ClassPass $pass): array => [
            'id' => $pass->id,
            'name' => $pass->typeName(),
            'status' => $pass->statusOn($today),
            'classes_count' => $pass->classes_count,
            'classes_left' => $pass->classesLeft(),
            'classes_booked' => $pass->classesHeld(),
            'starts_on' => $pass->starts_on->toDateString(),
            'ends_on' => $pass->ends_on->toDateString(),
            'covers_every_class' => $pass->passType === null || $pass->passType->covers_every_class,
            'class_types' => $pass->passType === null || $pass->passType->covers_every_class ? [] : $pass->passType->classTypes->sortBy('name')->map(fn (ClassType $classType): array => ['id' => $classType->id, 'name' => $classType->name])->values()->all(),
            'branch' => ['id' => $pass->branch_id, 'name' => (string) $pass->branch?->name],
            'price' => $pass->price,
            'amount_paid' => $balances[$pass->id]->amountPaid,
            'balance_due' => $balances[$pass->id]->balanceDue,
            'due_now' => AgreedParts::dueNowOn($pass) ?? $balances[$pass->id]->balanceDue,
            'parts' => AgreedParts::of($pass),
        ])->values()->all()]);
    }

    /**
     * Pay what is owed on the pass: its open link, or a new one for
     * everything still due; `pay` chooses `due_now` or `all`, as for a
     * membership.
     */
    public function pay(PayMyClassPassRequest $request): JsonResponse
    {
        $openPaymentLink = $request->openPaymentLink();

        if ($openPaymentLink !== null) {
            return $this->answer($openPaymentLink);
        }

        $request->paymentLinkToReplace()?->cancelForAnotherPlan();

        try {
            $paymentLink = PaymentLink::openForClassPass($request->pass(), $request->amount(), $request->pass()->branch, null, $request->chapaAccount(), route('api.v1.chapa.callback'));
        } catch (UniqueConstraintViolationException) {
            // A second tap opened the link first; a pass has one open link at a time.
            return $this->answer(PaymentLink::query()->whereBelongsTo($request->pass())->whereNull('class_pass_type_id')->pending()->sole());
        }

        return $this->answer($paymentLink)->setStatusCode(Response::HTTP_CREATED);
    }

    private static function saleOf(ClassPassType $passType): Sale
    {
        return new Sale(SaleKind::ClassPass, $passType->id, $passType->name, $passType->price);
    }

    private function answer(PaymentLink $paymentLink): JsonResponse
    {
        return (new MyPaymentLinkResource($paymentLink->load(MyPaymentLinkResource::RELATIONS)))->response();
    }
}

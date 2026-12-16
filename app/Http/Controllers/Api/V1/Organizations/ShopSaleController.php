<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\ShopSaleRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ShopSaleResource;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Desk shop sales in the staff app (ADR 0073), as in the panel: listing,
 * selling and voiding them. What the sale rules refuse is a 422.
 */
class ShopSaleController extends Controller
{
    /** The "how" that puts a member's sale on an invoice to pay later. */
    private const ON_INVOICE = 'invoice';

    /**
     * Sales at the staff member's branches, newest first, 50 a page.
     * Filters: ?member_id=, ?branch_id=, ?walk_in=1, ?voided=0|1.
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ShopSale::class);

        $request->validate([
            'member_id' => ['nullable', 'integer'],
            'branch_id' => ['nullable', 'integer'],
            'walk_in' => ['nullable', 'boolean'],
            'voided' => ['nullable', 'boolean'],
        ]);

        $sales = ShopSale::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->when($request->boolean('walk_in'), fn ($query) => $query->whereNull('member_id'))
            ->when($request->filled('voided'), fn ($query) => $request->boolean('voided') ? $query->whereNotNull('voided_at') : $query->whereNull('voided_at'))
            ->orderByDesc('number')
            ->paginate(50);

        ShopSaleResource::loadDetails(...$sales->items());

        return ShopSaleResource::collection($sales);
    }

    /**
     * Sell products at a branch the staff member works at, to ?member_id=
     * or a walk-in (none): lines of product_id and quantity, and how it is
     * paid: a desk method (cash, telebirr, cbe_birr, bank_transfer; the
     * transaction number for all but cash), or "invoice" for a member to
     * pay later, with an optional due_on. Responds with the sale.
     */
    public function store(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('create', ShopSale::class);

        $staff = $currentStaff->get();

        if (is_string($request->input('reference'))) {
            $request->merge(['reference' => Payment::tidyReference($request->string('reference')->toString()) ?: null]);
        }

        $method = PaymentMethod::tryFrom((string) $request->input('how'));
        $request->validate([
            'branch_id' => ['required', 'integer', Rule::in($staff->branchesWorkedAt()->modelKeys())],
            'member_id' => ['nullable', 'integer', Rule::requiredIf($request->input('how') === self::ON_INVOICE)],
            'lines' => ['required', 'array', 'min:1', 'max:'.ShopSale::MOST_LINES],
            'lines.*.product_id' => ['required', 'integer', Rule::exists(Product::class, 'id')->where('organization_id', $currentOrganization->get()->id)],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.StockMovement::MOST_QUANTITY],
            'how' => ['required', Rule::in([...array_map(fn (PaymentMethod $method): string => $method->value, PaymentMethod::forTheDesk()), self::ON_INVOICE])],
            'reference' => [
                Rule::requiredIf($method?->hasReference() ?? false),
                Rule::prohibitedIf($method === PaymentMethod::Cash || $request->input('how') === self::ON_INVOICE),
                'nullable',
                'string',
                'max:100',
                self::notRecordedAlready($method),
            ],
            'due_on' => ['nullable', 'date_format:Y-m-d', Rule::prohibitedIf($request->input('how') !== self::ON_INVOICE)],
        ], [
            'branch_id.in' => 'Choose a branch you work at.',
            'how.in' => 'Take it in cash, Telebirr, CBE Birr or by bank transfer, or put a member\'s sale on an invoice.',
            'member_id.required' => ShopSaleRefused::invoiceForAWalkIn()->getMessage(),
            'reference.required' => 'Enter the transaction number from the payment confirmation.',
            'reference.prohibited' => 'Only a payment by Telebirr, CBE Birr or bank transfer has a transaction number.',
        ]);

        $branch = Branch::query()->findOrFail($request->integer('branch_id'));
        $member = $request->filled('member_id') ? Member::query()->withTrashed()->findOrFail($request->integer('member_id')) : null;
        $products = Product::query()->withTrashed()->whereKey(array_map(fn (array $line): int => (int) $line['product_id'], (array) $request->input('lines')))->get()->keyBy('id');
        $lines = array_values(array_map(fn (array $line): array => ['product' => $products->get((int) $line['product_id']), 'quantity' => (int) $line['quantity']], (array) $request->input('lines')));

        $sale = $method === null && $member !== null
            ? ShopSale::sellOnInvoice($staff, $branch, $member, $lines, $request->filled('due_on') ? CarbonImmutable::parse($request->string('due_on')->toString()) : null)
            : ShopSale::sell($staff, $branch, $member, $lines, $method ?? PaymentMethod::Cash, $request->filled('reference') ? $request->string('reference')->toString() : null);

        ShopSaleResource::loadDetails($sale);

        return (new ShopSaleResource($sale))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(ShopSale $shopSale): ShopSaleResource
    {
        Gate::authorize('view', $shopSale);

        ShopSaleResource::loadDetails($shopSale);

        return new ShopSaleResource($shopSale);
    }

    /**
     * Void the sale, with the reason: its payment is voided, or its invoice
     * cancelled while nothing is paid on it, and the products go back into
     * stock. Owners and managers.
     */
    public function void(Request $request, ShopSale $shopSale, CurrentStaff $currentStaff): ShopSaleResource
    {
        Gate::authorize('void', $shopSale);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $shopSale->void($currentStaff->get(), $request->string('reason')->toString());

        ShopSaleResource::loadDetails($shopSale->refresh());

        return new ShopSaleResource($shopSale);
    }

    private static function notRecordedAlready(?PaymentMethod $method): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($method): void {
            $payment = $method !== null && is_string($value) ? Payment::recordedWithReference($method, $value) : null;

            if ($payment !== null) {
                $fail("This transaction number is already recorded, on receipt {$payment->receipt_number}.");
            }
        };
    }
}

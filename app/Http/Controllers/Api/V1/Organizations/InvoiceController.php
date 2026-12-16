<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\InvoiceResource;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Invoices in the staff app (ADR 0071), as in the panel: listing, raising
 * and cancelling them. Payments and payment links for an invoice go through
 * invoices/{id}/payments and /payment-link.
 */
class InvoiceController extends Controller
{
    /**
     * Invoices at the staff member's branches, newest first, 50 a page.
     * Filters: ?member_id=, ?status= (open, part_paid, paid, cancelled),
     * ?overdue=1.
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Invoice::class);

        $request->validate([
            'member_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::enum(InvoiceStatus::class)],
            'overdue' => ['nullable', 'boolean'],
        ]);

        $invoices = Invoice::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->when($request->filled('status'), fn ($query) => $query->withStatus($request->enum('status', InvoiceStatus::class) ?? InvoiceStatus::Open))
            ->when($request->boolean('overdue'), fn ($query) => $query->overdueOn($currentOrganization->get()->today()))
            ->orderByDesc('number')
            ->paginate(50);

        InvoiceResource::loadDetails(...$invoices->items());

        return InvoiceResource::collection($invoices);
    }

    /**
     * Raise an invoice to a member at a branch the staff member works at.
     * Each line names a charge from the price list (its name and price
     * unless given) or gives a description and a price each; quantity 1 to
     * 99, 1 when left out. The member is told. What the invoice rules refuse
     * is a 422.
     */
    public function store(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('create', Invoice::class);

        $request->validate([
            'member_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer', Rule::in($currentStaff->get()->branchesWorkedAt()->modelKeys())],
            ...self::lineRules($currentOrganization->get()->id),
            'due_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $invoice = Invoice::raise(
            $currentStaff->get(),
            Member::query()->findOrFail($request->integer('member_id')),
            Branch::query()->findOrFail($request->integer('branch_id')),
            self::linesFrom((array) $request->input('lines')),
            $request->filled('due_on') ? CarbonImmutable::parse($request->string('due_on')->toString()) : null,
            $request->filled('note') ? $request->string('note')->toString() : null,
        );

        InvoiceResource::loadDetails($invoice);

        return (new InvoiceResource($invoice))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Invoice $invoice): InvoiceResource
    {
        Gate::authorize('view', $invoice);

        InvoiceResource::loadDetails($invoice);

        return new InvoiceResource($invoice);
    }

    /**
     * Cancel the invoice, with the reason why, while nothing is paid on it
     * (void its payments first). Its open payment link is cancelled too.
     */
    public function cancel(Request $request, Invoice $invoice, CurrentStaff $currentStaff): InvoiceResource
    {
        Gate::authorize('cancel', $invoice);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $invoice->cancel($currentStaff->get(), $request->string('reason')->toString());

        InvoiceResource::loadDetails($invoice->refresh());

        return new InvoiceResource($invoice);
    }

    /**
     * The rules for an invoice's lines, shared with repeating invoices.
     *
     * @return array<string, list<mixed>>
     */
    public static function lineRules(int $organizationId): array
    {
        return [
            'lines' => ['required', 'array', 'min:1', 'max:20'],
            'lines.*.charge_id' => ['nullable', 'integer', Rule::exists(Charge::class, 'id')->where('organization_id', $organizationId)->whereNull('deleted_at')],
            'lines.*.description' => ['required_without:lines.*.charge_id', 'nullable', 'string', 'max:200'],
            'lines.*.quantity' => ['nullable', 'integer', 'min:1', 'max:'.Invoice::MOST_QUANTITY],
            'lines.*.unit_price' => ['required_without:lines.*.charge_id', 'nullable', 'string', new ValidMoneyAmount],
        ];
    }

    /**
     * The request's lines as Invoice::raise() takes them, a charge giving
     * its name and price where the line doesn't.
     *
     * @param  array<array-key, mixed>  $lines
     * @return list<array{description: string, quantity: int, unit_price: Money, charge_id: int|null}>
     */
    public static function linesFrom(array $lines): array
    {
        $charges = Charge::query()->whereKey(array_filter(array_map(fn (mixed $line): mixed => is_array($line) ? ($line['charge_id'] ?? null) : null, $lines)))->get()->keyBy('id');

        return array_values(array_map(function (array $line) use ($charges): array {
            $charge = isset($line['charge_id']) ? $charges->get((int) $line['charge_id']) : null;

            return [
                'description' => filled($line['description'] ?? null) ? (string) $line['description'] : (string) $charge?->name,
                'quantity' => (int) ($line['quantity'] ?? 1),
                'unit_price' => filled($line['unit_price'] ?? null) ? Money::of((string) $line['unit_price']) : ($charge === null ? Money::zero() : $charge->price),
                'charge_id' => $charge?->id,
            ];
        }, array_filter($lines, 'is_array')));
    }
}

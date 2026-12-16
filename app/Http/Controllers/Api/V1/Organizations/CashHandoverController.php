<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Enums\CashHandoverKind;
use App\Domains\Billing\Enums\CashHandoverStatus;
use App\Domains\Billing\Models\CashHandover;
use App\Domains\Billing\Receipts\CashHandoverSlip;
use App\Domains\Billing\Receipts\ExpenseReceipt;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\CashHandoverResource;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class CashHandoverController extends Controller
{
    /**
     * Cash handed over or banked, newest first, 50 a page (ADR 0070):
     * owners and accountants see all, managers their branches', everyone
     * those they gave or were given. Filters: ?status=, ?branch_id=, ?from=
     * and ?to= (the gym's days).
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', CashHandover::class);

        $request->validate([
            'status' => ['nullable', Rule::enum(CashHandoverStatus::class)],
            'branch_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $timezone = $currentOrganization->get()->timezone;

        $page = CashHandover::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('status'), fn ($query) => match (CashHandoverStatus::from($request->string('status')->toString())) {
                CashHandoverStatus::Waiting => $query->where('kind', CashHandoverKind::ToStaff)->whereNull('confirmed_at')->whereNull('cancelled_at'),
                CashHandoverStatus::Confirmed => $query->whereNotNull('confirmed_at'),
                CashHandoverStatus::Banked => $query->where('kind', CashHandoverKind::Banked)->whereNull('cancelled_at'),
                CashHandoverStatus::Cancelled => $query->whereNotNull('cancelled_at'),
            })
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('from'), fn ($query) => $query->where('handed_at', '>=', CarbonImmutable::parse($request->string('from')->toString(), $timezone)->utc()))
            ->when($request->filled('to'), fn ($query) => $query->where('handed_at', '<', CarbonImmutable::parse($request->string('to')->toString(), $timezone)->addDay()->utc()))
            ->with(CashHandoverResource::RELATIONS)
            ->orderByDesc('handed_at')
            ->orderByDesc('id')
            ->paginate(50);

        return CashHandoverResource::collection($page);
    }

    /**
     * Hand cash from your drawer at a branch to a person (kind to_staff,
     * to_staff_id) or bank it (kind banked, bank_reference, and optionally
     * a slip: a photo or PDF up to 5 MB, sent as a form). It comes off your
     * next cash count there.
     */
    public function store(Request $request, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('create', CashHandover::class);

        $request->validate([
            'branch_id' => ['required', 'integer'],
            'amount' => ['required', new ValidMoneyAmount],
            'kind' => ['required', Rule::enum(CashHandoverKind::class)],
            'to_staff_id' => ['required_if:kind,to_staff', 'nullable', 'integer'],
            'bank_reference' => ['required_if:kind,banked', 'nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'slip' => ['nullable', 'file', 'max:'.intdiv(ExpenseReceipt::MAX_BYTES, 1024)],
        ]);

        $staff = $currentStaff->get();
        $branch = Branch::query()->findOrFail($request->integer('branch_id'));
        $amount = Money::of($request->string('amount')->toString());
        $note = $request->filled('note') ? $request->string('note')->toString() : null;

        $handover = DB::transaction(function () use ($request, $staff, $branch, $amount, $note): CashHandover {
            $handover = $request->input('kind') === CashHandoverKind::Banked->value
                ? CashHandover::bank($staff, $branch, $amount, $request->string('bank_reference')->toString(), $note)
                : CashHandover::handTo($staff, $branch, $amount, Staff::query()->findOrFail($request->integer('to_staff_id')), $note);

            $slip = $request->file('slip');

            if ($slip !== null && ! is_array($slip)) {
                app(CashHandoverSlip::class)->attach($handover, (string) $slip->getContent());
            }

            return $handover;
        });

        return (new CashHandoverResource($handover->refresh()->load(CashHandoverResource::RELATIONS)))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(CashHandover $cashHandover): CashHandoverResource
    {
        Gate::authorize('view', $cashHandover);

        return new CashHandoverResource($cashHandover->load(CashHandoverResource::RELATIONS));
    }

    /**
     * Confirm you got the cash handed to you, once.
     */
    public function confirm(CashHandover $cashHandover, CurrentStaff $currentStaff): CashHandoverResource
    {
        Gate::authorize('confirm', $cashHandover);

        $cashHandover->confirm($currentStaff->get());

        return new CashHandoverResource($cashHandover->load(CashHandoverResource::RELATIONS));
    }

    /**
     * Cancel one recorded by mistake, with a reason, until it is confirmed
     * or counted.
     */
    public function cancel(Request $request, CashHandover $cashHandover, CurrentStaff $currentStaff): CashHandoverResource
    {
        Gate::authorize('cancel', $cashHandover);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $cashHandover->cancel($currentStaff->get(), $request->string('reason')->toString());

        return new CashHandoverResource($cashHandover->load(CashHandoverResource::RELATIONS));
    }
}

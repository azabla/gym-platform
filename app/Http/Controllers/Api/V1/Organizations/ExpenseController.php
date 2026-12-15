<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Receipts\ExpenseReceipt;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Payments\StoreExpenseRequest;
use App\Http\Resources\V1\ExpenseResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Expenses in the staff app (ADR 0047), as in the panel: owners and
 * accountants see and record every one, managers their branches'. Mistakes
 * are voided with a reason, never deleted.
 */
class ExpenseController extends Controller
{
    /**
     * Expenses newest first, with the total of those that count. Filters:
     * ?from= and ?to= (the day paid), ?branch_id= (or "gym" for the whole
     * gym's), ?expense_category_id=, ?method=, ?voided=0|1.
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Expense::class);

        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'branch_id' => ['nullable', Rule::when($request->input('branch_id') !== 'gym', 'integer')],
            'expense_category_id' => ['nullable', 'integer'],
            'method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'voided' => ['nullable', 'boolean'],
        ]);

        $wholeGym = $request->input('branch_id') === 'gym';

        $query = Expense::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('from'), fn ($query) => $query->where('paid_on', '>=', $request->string('from')->toString()))
            ->when($request->filled('to'), fn ($query) => $query->where('paid_on', '<=', $request->string('to')->toString()))
            ->when($wholeGym, fn ($query) => $query->whereNull('branch_id'))
            ->when(! $wholeGym && $request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('expense_category_id'), fn ($query) => $query->where('expense_category_id', $request->integer('expense_category_id')))
            ->when($request->filled('method'), fn ($query) => $query->where('method', $request->string('method')->toString()))
            ->when($request->filled('voided'), fn ($query) => $request->boolean('voided') ? $query->whereNotNull('voided_at') : $query->whereNull('voided_at'));

        $totals = Expense::totalsOf((clone $query)->counted());

        return ExpenseResource::collection(
            $query->with(['category' => fn ($query) => $query->withTrashed(), 'branch', 'recordedBy.user'])
                ->orderByDesc('paid_on')
                ->orderByDesc('id')
                ->paginate(50)
        )->additional(['totals' => ['spent' => $totals['spent'], 'count' => $totals['count']]]);
    }

    /**
     * Record an expense, with its receipt (a photo or PDF up to 5 MB) when
     * one is sent. Cash at a branch is paid from the recorder's drawer
     * unless from_drawer is false (ADR 0067). What the staff member may not
     * record is a 422.
     */
    public function store(StoreExpenseRequest $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization, ExpenseReceipt $receipts): JsonResponse
    {
        $expense = DB::transaction(function () use ($request, $currentStaff, $currentOrganization, $receipts): Expense {
            $expense = Expense::record(
                $currentStaff->get(),
                $request->category(),
                Money::of($request->string('amount')->toString()),
                $request->paidOn($currentOrganization->get()->today()),
                PaymentMethod::from($request->string('method')->toString()),
                $request->branch(),
                $request->input('payee'),
                $request->input('reference'),
                $request->input('note'),
                fromDrawer: $request->fromDrawer(),
            );

            $receipt = $request->file('receipt');

            if ($receipt !== null) {
                $receipts->attach($expense, (string) $receipt->getContent());
            }

            return $expense;
        });

        return (new ExpenseResource(self::withDetails($expense)))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Expense $expense): ExpenseResource
    {
        Gate::authorize('view', $expense);

        return new ExpenseResource(self::withDetails($expense));
    }

    /**
     * Attach or replace the expense's receipt: a photo or PDF up to 5 MB.
     */
    public function receipt(Request $request, Expense $expense, ExpenseReceipt $receipts): ExpenseResource
    {
        Gate::authorize('void', $expense);

        $request->validate(['receipt' => ['required', 'file', 'max:'.intdiv(ExpenseReceipt::MAX_BYTES, 1024)]]);
        $receipts->attach($expense, (string) $request->file('receipt')?->getContent());

        return new ExpenseResource(self::withDetails($expense));
    }

    /**
     * Void an expense recorded by mistake, with the reason why.
     */
    public function void(Request $request, Expense $expense, CurrentStaff $currentStaff): ExpenseResource
    {
        Gate::authorize('void', $expense);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $expense->void($currentStaff->get(), $request->string('reason')->toString());

        return new ExpenseResource(self::withDetails($expense->refresh()));
    }

    private static function withDetails(Expense $expense): Expense
    {
        return $expense->load(['category' => fn ($query) => $query->withTrashed(), 'branch', 'recordedBy.user']);
    }
}

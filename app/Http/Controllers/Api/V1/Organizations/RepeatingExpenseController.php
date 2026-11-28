<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\RepeatingExpenseResource;
use App\Rules\ValidMoneyAmount;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Expenses that repeat monthly, such as rent and salaries (ADR 0047): each
 * is recorded by itself on its day until it is stopped or ends.
 */
class RepeatingExpenseController extends Controller
{
    /**
     * Repeating expenses the staff member sees, running ones first.
     * Filter: ?stopped=0|1.
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', RepeatingExpense::class);

        $request->validate(['stopped' => ['nullable', 'boolean']]);

        $repeating = RepeatingExpense::query()
            ->seenBy($currentStaff->get())
            ->when($request->filled('stopped'), fn ($query) => $request->boolean('stopped') ? $query->whereNotNull('stopped_at') : $query->whereNull('stopped_at'))
            ->with(['category' => fn ($query) => $query->withTrashed(), 'branch'])
            ->orderByRaw('stopped_at is not null')
            ->orderBy('day_of_month')
            ->orderBy('id')
            ->paginate(50);

        return RepeatingExpenseResource::collection($repeating);
    }

    /**
     * Start one: a day of the month from 1 to 28, from starts_on (today
     * unless given) to ends_on, if any. No branch_id means the whole gym.
     */
    public function store(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('create', RepeatingExpense::class);

        $gymId = $currentOrganization->get()->getKey();
        $today = $currentOrganization->get()->today();

        $request->validate([
            'expense_category_id' => ['required', 'integer', Rule::exists('expense_categories', 'id')->where('organization_id', $gymId)],
            'amount' => ['required', new ValidMoneyAmount],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->where('organization_id', $gymId)],
            'day_of_month' => ['required', 'integer', 'between:1,28'],
            'starts_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$today->toDateString()],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
            'payee' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $repeating = RepeatingExpense::start(
            $currentStaff->get(),
            ExpenseCategory::query()->withTrashed()->findOrFail($request->integer('expense_category_id')),
            Money::of($request->string('amount')->toString()),
            PaymentMethod::from($request->string('method')->toString()),
            $request->filled('branch_id') ? Branch::query()->findOrFail($request->integer('branch_id')) : null,
            $request->integer('day_of_month'),
            $request->filled('starts_on') ? CarbonImmutable::parse($request->string('starts_on')->toString()) : $today,
            $request->filled('ends_on') ? CarbonImmutable::parse($request->string('ends_on')->toString()) : null,
            $request->input('payee'),
            $request->input('note'),
        );

        return (new RepeatingExpenseResource($repeating->load(['category', 'branch'])))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Stop it: nothing more is recorded; what was recorded stays.
     */
    public function stop(RepeatingExpense $repeatingExpense, CurrentStaff $currentStaff): RepeatingExpenseResource
    {
        Gate::authorize('update', $repeatingExpense);

        $repeatingExpense->stop($currentStaff->get());

        return new RepeatingExpenseResource($repeatingExpense->refresh()->load(['category' => fn ($query) => $query->withTrashed(), 'branch']));
    }
}

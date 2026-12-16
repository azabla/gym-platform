<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Repeats\Repetition;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\RepeatingInvoiceResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Invoices raised again every month or week, in the staff app (ADR 0072),
 * as in the panel: each run is raised at 08:00 on its day, until stopped.
 */
class RepeatingInvoiceController extends Controller
{
    /**
     * Repeats at the staff member's branches, the next to run first, 50 a
     * page. Filters: ?member_id=, ?status= (running, stopped).
     */
    public function index(Request $request, CurrentStaff $currentStaff): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', RepeatingInvoice::class);

        $request->validate([
            'member_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['running', 'stopped'])],
        ]);

        $repeats = RepeatingInvoice::query()
            ->seenBy($currentStaff->get())
            ->with(RepeatingInvoiceResource::RELATIONS)
            ->when($request->filled('member_id'), fn ($query) => $query->where('member_id', $request->integer('member_id')))
            ->when($request->input('status') === 'running', fn ($query) => $query->running())
            ->when($request->input('status') === 'stopped', fn ($query) => $query->whereNull('next_run_at'))
            ->orderByRaw('next_run_at IS NULL, next_run_at')
            ->orderBy('id')
            ->paginate(50);

        return RepeatingInvoiceResource::collection($repeats);
    }

    /**
     * Repeat an invoice to a member at a branch the staff member works at:
     * lines as for an invoice, monthly on a day (1 to 28) or weekly on a
     * weekday (1 Monday to 7 Sunday), each due due_after_days (0 to 60, 7
     * when left out) after it is raised. With raise_now (the default) the
     * first invoice is raised now and the repeat starts tomorrow, as in the
     * panel; without, the first is raised on its day.
     */
    public function store(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('create', RepeatingInvoice::class);

        $gym = $currentOrganization->get();
        $request->validate([
            'member_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer', Rule::in($currentStaff->get()->branchesWorkedAt()->modelKeys())],
            ...InvoiceController::lineRules($gym->id),
            ...self::whenRules($request),
            'due_after_days' => ['nullable', 'integer', 'min:0', 'max:'.RepeatingInvoice::MOST_DUE_AFTER_DAYS],
            'note' => ['nullable', 'string', 'max:500'],
            'raise_now' => ['nullable', 'boolean'],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $staff = $currentStaff->get();
        $member = Member::query()->withTrashed()->findOrFail($request->integer('member_id'));
        $branch = Branch::query()->findOrFail($request->integer('branch_id'));
        $lines = InvoiceController::linesFrom((array) $request->input('lines'));
        $dueAfterDays = $request->filled('due_after_days') ? $request->integer('due_after_days') : RepeatingInvoice::DUE_AFTER_DAYS;
        $note = $request->filled('note') ? $request->string('note')->toString() : null;
        $raiseNow = $request->boolean('raise_now', true);
        $today = $gym->today();
        $repetition = new Repetition(
            $request->string('frequency')->toString(),
            $request->integer('day'),
            RepeatingInvoice::RAISED_AT,
            $gym->timezone,
            ($raiseNow ? $today->addDay() : $today)->toDateString(),
        );

        $repeating = DB::transaction(function () use ($staff, $member, $branch, $lines, $repetition, $dueAfterDays, $note, $raiseNow, $today): RepeatingInvoice {
            $repeating = RepeatingInvoice::start($staff, $member, $branch, $lines, $repetition, $dueAfterDays, $note);

            if ($raiseNow) {
                Invoice::raise($staff, $member, $branch, $lines, $today->addDays($dueAfterDays), $note, $repeating);
            }

            return $repeating;
        });

        return (new RepeatingInvoiceResource($this->loaded($repeating)))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(RepeatingInvoice $repeatingInvoice): RepeatingInvoiceResource
    {
        Gate::authorize('view', $repeatingInvoice);

        return new RepeatingInvoiceResource($this->loaded($repeatingInvoice));
    }

    /**
     * Change its lines, when it repeats, the days to pay or the note, from
     * the next invoice; those raised keep theirs. What is left out stays.
     */
    public function update(Request $request, RepeatingInvoice $repeatingInvoice, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): RepeatingInvoiceResource
    {
        Gate::authorize('update', $repeatingInvoice);

        $request->validate([
            ...array_map(fn (array $rules): array => array_map(fn (mixed $rule): mixed => $rule === 'required' ? 'sometimes' : $rule, $rules), InvoiceController::lineRules($currentOrganization->get()->id)),
            ...self::whenRules($request, sometimes: true),
            'due_after_days' => ['sometimes', 'integer', 'min:0', 'max:'.RepeatingInvoice::MOST_DUE_AFTER_DAYS],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $frequency = $request->filled('frequency') ? $request->string('frequency')->toString() : $repeatingInvoice->frequency;
        $day = $request->filled('day') ? $request->integer('day') : $repeatingInvoice->day;

        $repeatingInvoice->change($currentStaff->get(), [
            ...($request->has('lines') ? ['lines' => InvoiceController::linesFrom((array) $request->input('lines'))] : []),
            ...($request->has('due_after_days') ? ['due_after_days' => $request->integer('due_after_days')] : []),
            ...($request->has('note') ? ['note' => $request->filled('note') ? $request->string('note')->toString() : null] : []),
            ...($frequency === $repeatingInvoice->frequency && $day === $repeatingInvoice->day ? [] : [
                'repetition' => new Repetition($frequency, $day, $repeatingInvoice->time, $currentOrganization->get()->timezone, $repeatingInvoice->starts_on->toDateString()),
            ]),
        ]);

        return new RepeatingInvoiceResource($this->loaded($repeatingInvoice->refresh()));
    }

    /**
     * Stop it, with an optional reason: no more invoices. Those raised stay,
     * and are still owed.
     */
    public function stop(Request $request, RepeatingInvoice $repeatingInvoice, CurrentStaff $currentStaff): RepeatingInvoiceResource
    {
        Gate::authorize('stop', $repeatingInvoice);

        $request->validate(['reason' => ['nullable', 'string', 'max:200']]);
        $repeatingInvoice->stop($currentStaff->get(), $request->filled('reason') ? $request->string('reason')->toString() : null);

        return new RepeatingInvoiceResource($this->loaded($repeatingInvoice->refresh()));
    }

    /**
     * Monthly on a day 1 to 28, or weekly on a weekday 1 (Monday) to 7;
     * when changing, both or neither.
     *
     * @return array<string, list<mixed>>
     */
    private static function whenRules(Request $request, bool $sometimes = false): array
    {
        return [
            'frequency' => [$sometimes ? 'required_with:day' : 'required', Rule::in([Repetition::MONTHLY, Repetition::WEEKLY])],
            'day' => [$sometimes ? 'required_with:frequency' : 'required', 'integer', 'min:1', 'max:'.($request->input('frequency') === Repetition::WEEKLY ? 7 : 28)],
        ];
    }

    private function loaded(RepeatingInvoice $repeating): RepeatingInvoice
    {
        return $repeating->load([...RepeatingInvoiceResource::RELATIONS, 'invoices' => fn ($query) => $query->latest('id')->limit(10)]);
    }
}

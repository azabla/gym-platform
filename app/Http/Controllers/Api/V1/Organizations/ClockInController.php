<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ClockInDetails;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Clocking in and out in the staff app (ADR 0079), with the 4 digits the
 * screen at the branch shows, and for owners and managers the times to check
 * and correct. What the rules refuse is a 422 on the field.
 */
class ClockInController extends Controller
{
    private const MOMENT = 'date_format:Y-m-d\TH:i:sP';

    public function __construct(private CurrentStaff $currentStaff, private CurrentOrganization $currentOrganization) {}

    /**
     * Whether the signed-in staff member is in (`clocked_in`, or null), the
     * `branches` of theirs where a screen shows the code, and the `shift`
     * going on or starting within two hours, or null.
     */
    public function mine(): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $staff = $this->currentStaff->get();
        $timezone = $this->currentOrganization->get()->timezone;
        $open = ClockIn::openOf($staff);
        $shift = Shift::nowOrSoon($staff, CarbonImmutable::now());

        return response()->json(['data' => [
            'clocked_in' => $open === null ? null : self::own($open, $timezone),
            'branches' => ClockInScreen::branchesOf($staff)->map(fn (Branch $branch): array => ['id' => $branch->id, 'name' => $branch->name])->values()->all(),
            'shift' => $shift === null ? null : [
                'id' => $shift->id,
                'branch' => ['id' => $shift->branch_id, 'name' => (string) $shift->branch?->name],
                'starts_at' => $shift->starts_at->setTimezone($timezone)->toIso8601String(),
                'ends_at' => $shift->ends_at->setTimezone($timezone)->toIso8601String(),
            ],
        ]]);
    }

    /**
     * Clock in at `branch_id` with the `code` its screen shows. Five wrong
     * codes in a row and they wait ten minutes.
     */
    public function in(Request $request): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $request->validate([
            'branch_id' => ['required', 'integer', Rule::in($this->currentStaff->get()->branchesWorkedAt()->modelKeys())],
            ...self::codeRules(),
        ]);

        $clockIn = ClockIn::in($this->currentStaff->get(), Branch::query()->findOrFail($request->integer('branch_id')), $request->string('code')->toString(), CarbonImmutable::now());

        return response()->json(['data' => self::own($clockIn, $this->currentOrganization->get()->timezone)], Response::HTTP_CREATED);
    }

    /**
     * Clock out with the `code` the screen shows at the branch they are in
     * at.
     */
    public function out(Request $request): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $request->validate(self::codeRules());

        $clockIn = ClockIn::out($this->currentStaff->get(), $request->string('code')->toString(), CarbonImmutable::now());

        return response()->json(['data' => self::own($clockIn, $this->currentOrganization->get()->timezone)]);
    }

    /**
     * Who is in now at the staff member's branches or ?branch_id=, for
     * everyone. `late` lists who hasn't come for a shift going on, for those
     * who see the rota, and is null for others.
     */
    public function inNow(Request $request): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $branchIds = $this->branchIdsIn($request);
        $gym = $this->currentOrganization->get();

        $in = ClockIn::query()->narrowedTo('in')
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->with(['staff.user', 'branch'])
            ->orderBy('clocked_in_at')
            ->get();

        return response()->json([
            'data' => $in->map(fn (ClockIn $clockIn): array => [
                'staff' => self::person($clockIn->staff),
                'branch' => ['id' => $clockIn->branch_id, 'name' => (string) $clockIn->branch?->name],
                'clocked_in_at' => $clockIn->clocked_in_at->setTimezone($gym->timezone)->toIso8601String(),
            ])->values()->all(),
            'late' => Gate::denies('viewAny', Shift::class) ? null : ShiftStandings::lateNow($gym, $branchIds, CarbonImmutable::now())->map(fn (Shift $shift): array => [
                'shift_id' => $shift->id,
                'staff' => self::person($shift->staff),
                'branch' => ['id' => $shift->branch_id, 'name' => (string) $shift->branch?->name],
                'starts_at' => $shift->starts_at->setTimezone($gym->timezone)->toIso8601String(),
                'ends_at' => $shift->ends_at->setTimezone($gym->timezone)->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * When everyone came and went, the latest first, 50 a page, for owners,
     * managers and accountants. Filters: ?staff_id=, ?branch_id=, ?from= and
     * ?to= (the gym's days) and ?status=: `to_check` (closed for someone who
     * forgot to clock out), `in`, `by_hand` or `removed`, which are left out
     * otherwise.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', ClockIn::class);
        $request->validate([
            'staff_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(['to_check', 'in', 'by_hand', 'removed'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
        ]);

        $branchIds = $this->branchIdsIn($request);
        $timezone = $this->currentOrganization->get()->timezone;
        $page = ClockIn::query()
            ->narrowedTo($request->filled('status') ? $request->string('status')->toString() : null)
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($request->filled('staff_id'), fn ($query) => $query->where('staff_id', $request->integer('staff_id')))
            ->when($request->filled('from'), fn ($query) => $query->where('clocked_in_at', '>=', CarbonImmutable::parse($request->string('from')->toString(), $timezone)->utc()))
            ->when($request->filled('to'), fn ($query) => $query->where('clocked_in_at', '<', CarbonImmutable::parse($request->string('to')->toString(), $timezone)->addDay()->utc()))
            ->with(ClockInDetails::RELATIONS)
            ->orderByDesc('clocked_in_at')
            ->orderByDesc('id')
            ->paginate(50);
        $shifts = ShiftStandings::shiftsOf($page->getCollection()->toBase(), CarbonImmutable::now());

        return JsonResource::collection($page->through(fn (ClockIn $clockIn): array => ClockInDetails::of($clockIn, $shifts[$clockIn->id] ?? null, $timezone)));
    }

    /**
     * Record a time for someone who couldn't clock in: `staff_id`,
     * `branch_id`, `clocked_in_at`, `clocked_out_at` unless they are still
     * in (both ISO 8601 with their offset), and a `reason`.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', ClockIn::class);
        $request->validate([
            'staff_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer', Rule::in($this->currentStaff->get()->branchesWorkedAt()->modelKeys())],
            ...self::timeRules(),
        ]);

        $person = Staff::query()->findOrFail($request->integer('staff_id'));
        Gate::authorize('correct', [Shift::class, $person]);

        $clockIn = ClockIn::record(
            $person,
            Branch::query()->findOrFail($request->integer('branch_id')),
            CarbonImmutable::parse($request->string('clocked_in_at')->toString())->utc(),
            self::momentIn($request, 'clocked_out_at'),
            $request->string('reason')->toString(),
            $this->currentStaff->get(),
            CarbonImmutable::now(),
        );

        return $this->answerWith($clockIn, Response::HTTP_CREATED);
    }

    /**
     * Correct a time, with `clocked_in_at`, `clocked_out_at` (null or left
     * out when they are still in) and a `reason`; what it was is kept in
     * `changes`. A manager can't correct their own.
     */
    public function update(Request $request, ClockIn $clockIn): JsonResponse
    {
        Gate::authorize('correct', $clockIn);
        $request->validate(self::timeRules());

        $clockIn->correct(
            CarbonImmutable::parse($request->string('clocked_in_at')->toString())->utc(),
            self::momentIn($request, 'clocked_out_at'),
            $request->string('reason')->toString(),
            $this->currentStaff->get(),
            CarbonImmutable::now(),
        );

        return $this->answerWith($clockIn);
    }

    /**
     * Remove one made by mistake, with a `reason`: it counts nowhere, and
     * stays on record.
     */
    public function remove(Request $request, ClockIn $clockIn): JsonResponse
    {
        Gate::authorize('correct', $clockIn);
        $request->validate(['reason' => ['required', 'string', 'max:200']]);
        $clockIn->remove($request->string('reason')->toString(), $this->currentStaff->get(), CarbonImmutable::now());

        return $this->answerWith($clockIn);
    }

    private function answerWith(ClockIn $clockIn, int $status = Response::HTTP_OK): JsonResponse
    {
        $clockIn->refresh()->load(ClockInDetails::RELATIONS);
        $shift = ShiftStandings::shiftsOf(collect([$clockIn]), CarbonImmutable::now())[$clockIn->id] ?? null;

        return response()->json(['data' => ClockInDetails::of($clockIn, $shift, $this->currentOrganization->get()->timezone)], $status);
    }

    /**
     * The branch asked for, one of theirs, or all of theirs: null is every
     * branch.
     *
     * @return list<int>|null
     */
    private function branchIdsIn(Request $request): ?array
    {
        $staff = $this->currentStaff->get();
        $request->validate(['branch_id' => ['nullable', 'integer', Rule::in($staff->branchesWorkedAt()->modelKeys())]]);

        return $request->filled('branch_id') ? [$request->integer('branch_id')] : $staff->limitedToBranchIds();
    }

    /**
     * @return array{id: int, branch: array{id: int, name: string}, clocked_in_at: string, clocked_out_at: string|null, minutes: int|null}
     */
    private static function own(ClockIn $clockIn, string $timezone): array
    {
        return [
            'id' => $clockIn->id,
            'branch' => ['id' => $clockIn->branch_id, 'name' => (string) $clockIn->branch?->name],
            'clocked_in_at' => $clockIn->clocked_in_at->setTimezone($timezone)->toIso8601String(),
            'clocked_out_at' => $clockIn->clocked_out_at?->setTimezone($timezone)->toIso8601String(),
            'minutes' => $clockIn->clocked_out_at === null ? null : $clockIn->minutes(),
        ];
    }

    /**
     * @return array{id: int, name: string, role: string}|null
     */
    private static function person(?Staff $staff): ?array
    {
        return $staff === null ? null : ['id' => $staff->id, 'name' => (string) $staff->user?->name, 'role' => $staff->role->value];
    }

    /**
     * @return array<string, list<string>>
     */
    private static function codeRules(): array
    {
        return ['code' => ['required', 'string', 'digits:'.ClockInScreen::DIGITS]];
    }

    /**
     * @return array<string, list<string>>
     */
    private static function timeRules(): array
    {
        return [
            'clocked_in_at' => ['required', self::MOMENT],
            'clocked_out_at' => ['nullable', self::MOMENT],
            'reason' => ['required', 'string', 'max:200'],
        ];
    }

    private static function momentIn(Request $request, string $field): ?CarbonImmutable
    {
        return $request->filled($field) ? CarbonImmutable::parse($request->string($field)->toString())->utc() : null;
    }
}

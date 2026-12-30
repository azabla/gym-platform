<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Swapping shifts in the staff app (ADR 0085), as on the panel's My shifts
 * and Requests. The colleague agrees, then an owner or manager approves, and
 * only then does the rota change.
 */
class ShiftSwapController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private CurrentOrganization $currentOrganization, private CurrentStaff $currentStaff) {}

    /**
     * The swaps the staff member asked for, is asked or could take, and for owners and
     * managers those agreed between staff they manage, the newest first.
     * With ?waiting=1, only the ones waiting for the staff member.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $request->validate(['waiting' => ['nullable', 'boolean']]);
        $staff = $this->currentStaff->get();

        $page = ShiftSwap::query()
            ->with(['staff.user', 'staff.branches', 'colleague.user', 'colleague.branches', 'answeredBy.user', 'branch', 'backBranch', 'shift', 'backShift'])
            ->seenBy($staff, CarbonImmutable::now())
            ->when($request->boolean('waiting'), fn ($query) => $query->waitingFor($staff, CarbonImmutable::now()))
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'data' => array_map($this->describe(...), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * The colleagues one of the staff member's own shifts can be swapped
     * with: whether each `can_take` it, and their shifts it could be
     * exchanged for.
     */
    public function colleagues(Shift $shift): JsonResponse
    {
        Gate::authorize('askToSwap', [ShiftSwap::class, $shift]);
        $now = CarbonImmutable::now();

        return response()->json(['data' => ShiftSwap::colleaguesOf($shift)->map(fn (Staff $colleague): array => [
            'id' => $colleague->id,
            'name' => (string) $colleague->user?->name,
            'can_take' => ShiftSwap::refusalToSwap($shift, $colleague, null, $now) === null,
            'exchanges' => ShiftSwap::exchangesWith($shift, $colleague, $now)
                ->map(fn (Shift $back): array => ['id' => $back->id, ...$this->times($back->starts_at, $back->ends_at, $back->branch_id, $back->branch?->name)])->values()->all(),
        ])->values()->all()]);
    }

    /**
     * Ask a colleague to take one's own `shift_id`, or, with `back_shift_id`,
     * to exchange it for that shift of theirs; or, with `for_everyone`
     * instead of a colleague, offer it to all who could take it. An optional
     * `note`.
     */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'shift_id' => ['required', 'integer'],
            'for_everyone' => ['nullable', 'boolean'],
            'colleague_staff_id' => [Rule::requiredIf(! $request->boolean('for_everyone')), 'prohibited_if:for_everyone,true', 'integer'],
            'back_shift_id' => ['nullable', 'prohibited_if:for_everyone,true', 'integer'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $shift = Shift::query()->findOrFail($request->integer('shift_id'));
        Gate::authorize('askToSwap', [ShiftSwap::class, $shift]);

        $swap = $request->boolean('for_everyone') ? ShiftSwap::offer($shift, $request->input('note'), CarbonImmutable::now()) : ShiftSwap::ask(
            $shift,
            Staff::query()->findOrFail($request->integer('colleague_staff_id')),
            $request->filled('back_shift_id') ? Shift::query()->findOrFail($request->integer('back_shift_id')) : null,
            $request->input('note'),
            CarbonImmutable::now(),
        );

        return response()->json(['data' => $this->describe($swap)], Response::HTTP_CREATED);
    }

    /**
     * Agree, as the colleague asked, or take one offered to everyone. It then
     * waits for approval.
     */
    public function accept(ShiftSwap $shiftSwap): JsonResponse
    {
        Gate::authorize('acceptSwap', $shiftSwap);
        $shiftSwap->accept($this->currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => $this->describe($shiftSwap)]);
    }

    /**
     * Don't agree, or no longer, while it isn't approved.
     */
    public function decline(ShiftSwap $shiftSwap): JsonResponse
    {
        Gate::authorize('declineSwap', $shiftSwap);
        $shiftSwap->decline();

        return response()->json(['data' => $this->describe($shiftSwap)]);
    }

    /**
     * Take back a swap one asked for, while it isn't approved.
     */
    public function withdraw(ShiftSwap $shiftSwap): JsonResponse
    {
        Gate::authorize('withdrawSwap', $shiftSwap);
        $shiftSwap->withdraw();

        return response()->json(['data' => $this->describe($shiftSwap)]);
    }

    /**
     * Approve it: the rota changes, and both are told.
     */
    public function approve(ShiftSwap $shiftSwap): JsonResponse
    {
        Gate::authorize('approveSwap', $shiftSwap);
        $shiftSwap->approve($this->currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => $this->describe($shiftSwap)]);
    }

    /**
     * Refuse it, with an optional `note` they see.
     */
    public function refuse(Request $request, ShiftSwap $shiftSwap): JsonResponse
    {
        Gate::authorize('approveSwap', $shiftSwap);
        $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        $shiftSwap->refuse($request->input('note'), $this->currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => $this->describe($shiftSwap)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(ShiftSwap $swap): array
    {
        $status = $swap->statusOn(CarbonImmutable::now());
        $isOpen = in_array($status, SwapStatus::OPEN, true);

        return [
            'id' => $swap->id,
            'status' => $status->value,
            'staff' => ['id' => $swap->staff_id, 'name' => (string) $swap->staff?->user?->name],
            'is_for_everyone' => $swap->is_for_everyone,
            'colleague' => $swap->colleague === null ? null : ['id' => $swap->colleague->id, 'name' => (string) $swap->colleague->user?->name],
            'shift' => $this->times($swap->starts_at, $swap->ends_at, $swap->branch_id, $swap->branch?->name),
            'in_return' => $swap->back_starts_at === null || $swap->back_ends_at === null || $swap->back_branch_id === null
                ? null
                : $this->times($swap->back_starts_at, $swap->back_ends_at, $swap->back_branch_id, $swap->backBranch?->name),
            'note' => $swap->note,
            'answered_by' => $swap->answeredBy?->user?->name,
            'answered_at' => $swap->answered_at?->toIso8601String(),
            'answer_note' => $swap->answer_note,
            'can_accept' => $status === SwapStatus::Asked && Gate::allows('acceptSwap', $swap),
            'can_decline' => $isOpen && Gate::allows('declineSwap', $swap),
            'can_withdraw' => $isOpen && Gate::allows('withdrawSwap', $swap),
            'can_approve' => $status === SwapStatus::Accepted && Gate::allows('approveSwap', $swap),
        ];
    }

    /**
     * @return array{day: string, starts_at: string, ends_at: string, branch: array{id: int, name: string}}
     */
    private function times(CarbonImmutable $startsAt, CarbonImmutable $endsAt, int $branchId, ?string $branch): array
    {
        $timezone = $this->currentOrganization->get()->timezone;

        return [
            'day' => $startsAt->setTimezone($timezone)->toDateString(),
            'starts_at' => $startsAt->setTimezone($timezone)->toIso8601String(),
            'ends_at' => $endsAt->setTimezone($timezone)->toIso8601String(),
            'branch' => ['id' => $branchId, 'name' => (string) $branch],
        ];
    }
}

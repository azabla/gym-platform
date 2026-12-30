<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Enums\RequestStatus;
use App\Domains\Shifts\Leave\LeaveFacts;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\Shift;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Asking for time off in the staff app (ADR 0085), and answering, as on the
 * panel's Requests. Nothing changes until it is approved.
 */
class LeaveRequestController extends Controller
{
    private const PER_PAGE = 50;

    public function __construct(private CurrentStaff $currentStaff) {}

    /**
     * The staff member's own requests and, for owners and managers, those of
     * the staff they manage: waiting ones first, then the newest. Narrowed
     * by ?status= (waiting, approved, refused or withdrawn).
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $request->validate(['status' => ['nullable', Rule::enum(RequestStatus::class)]]);

        $page = LeaveRequest::query()
            ->with(['staff.user', 'staff.branches', 'answeredBy.user'])
            ->seenBy($this->currentStaff->get())
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [RequestStatus::Waiting->value])
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE);

        return response()->json([
            'data' => array_map(self::describe(...), $page->items()),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * One request with what it means, for whoever asked or answers: the
     * working `days` and `minutes` it takes, `left_after`, the annual days
     * left by the end of each leave year (below zero when over), and a
     * trainer's `sessions` cancelled and `classes` left without them. Who
     * answers also gets the names of `others_off`.
     */
    public function show(LeaveRequest $leaveRequest): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        abort_unless(LeaveRequest::query()->seenBy($this->currentStaff->get())->whereKey($leaveRequest->id)->exists(), Response::HTTP_NOT_FOUND);
        $person = $leaveRequest->staff()->firstOrFail();
        $facts = LeaveFacts::of($person, $leaveRequest->kind ?? LeaveKind::Other, $leaveRequest->starts_on, $leaveRequest->ends_on);

        return response()->json(['data' => [
            ...self::describe($leaveRequest),
            'days' => $facts->days,
            'minutes' => $facts->minutes,
            'left_after' => array_map(fn (string $day, int $left): array => ['ends_on' => $day, 'left' => $left], array_keys($facts->leftAfter), $facts->leftAfter),
            'sessions' => $facts->sessions,
            'classes' => $facts->classes,
            'others_off' => Gate::allows('answerLeave', $leaveRequest) ? LeaveFacts::othersOff($person, $leaveRequest->starts_on, $leaveRequest->ends_on) : null,
        ]]);
    }

    /**
     * Ask for time off: `kind` (annual, sick, unpaid or other), `starts_on`
     * and `ends_on`, both included and up to 31 days back (from today for a
     * trainer), and an optional `reason`. Owners add their own instead.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('askForLeave', LeaveRequest::class);
        $request->validate([
            'kind' => ['required', Rule::enum(LeaveKind::class)],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        $asked = LeaveRequest::ask(
            $this->currentStaff->get(),
            LeaveKind::from($request->string('kind')->toString()),
            CarbonImmutable::parse($request->string('starts_on')->toString()),
            CarbonImmutable::parse($request->string('ends_on')->toString()),
            $request->input('reason'),
        );

        return response()->json(['data' => self::describe($asked)], Response::HTTP_CREATED);
    }

    /**
     * Take back a request nobody answered yet.
     */
    public function withdraw(LeaveRequest $leaveRequest): JsonResponse
    {
        Gate::authorize('withdrawLeave', $leaveRequest);
        $leaveRequest->withdraw();

        return response()->json(['data' => self::describe($leaveRequest)]);
    }

    /**
     * Approve it: the days become their time off, and they are told.
     */
    public function approve(LeaveRequest $leaveRequest): JsonResponse
    {
        Gate::authorize('answerLeave', $leaveRequest);
        $leaveRequest->approve($this->currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => self::describe($leaveRequest)]);
    }

    /**
     * Refuse it, with an optional `note` they see.
     */
    public function refuse(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        Gate::authorize('answerLeave', $leaveRequest);
        $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        $leaveRequest->refuse($request->input('note'), $this->currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => self::describe($leaveRequest)]);
    }

    /**
     * @return array{id: int, staff: array{id: int, name: string}, kind: string|null, starts_on: string, ends_on: string, reason: string|null, status: string, answered_by: string|null, answered_at: string|null, answer_note: string|null, can_answer: bool, can_withdraw: bool}
     */
    private static function describe(LeaveRequest $request): array
    {
        $isWaiting = $request->status === RequestStatus::Waiting;

        return [
            'id' => $request->id,
            'staff' => ['id' => $request->staff_id, 'name' => (string) $request->staff?->user?->name],
            'kind' => $request->kind?->value,
            'starts_on' => $request->starts_on->toDateString(),
            'ends_on' => $request->ends_on->toDateString(),
            'reason' => $request->reason,
            'status' => $request->status->value,
            'answered_by' => $request->answeredBy?->user?->name,
            'answered_at' => $request->answered_at?->toIso8601String(),
            'answer_note' => $request->answer_note,
            'can_answer' => $isWaiting && Gate::allows('answerLeave', $request),
            'can_withdraw' => $isWaiting && Gate::allows('withdrawLeave', $request),
        ];
    }
}

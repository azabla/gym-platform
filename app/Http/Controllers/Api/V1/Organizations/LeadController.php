<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\LeadNoteKind;
use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\PhoneNumber\PhoneNumber;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Concerns\WhoSentThem;
use App\Http\Resources\V1\LeadResource;
use App\Rules\ValidPhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Leads in the staff app (ADR 0075), as in the panel, for owners, managers
 * and receptionists: those at their branches and those who named none. What
 * the lead rules refuse is a 422 on the field.
 */
class LeadController extends Controller
{
    public function __construct(private CurrentStaff $currentStaff, private CurrentOrganization $currentOrganization) {}

    /**
     * Leads, the latest added first, 50 a page. Filters: ?status= (new,
     * contacted, trial, joined, lost), ?open=1, ?due=1 (to follow up today
     * or before, the longest waiting first), ?branch_id=,
     * ?assigned_staff_id= and ?search= (part of a name or phone).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Lead::class);

        $request->validate([
            'status' => ['nullable', Rule::enum(LeadStatus::class)],
            'open' => ['nullable', 'boolean'],
            'due' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer'],
            'assigned_staff_id' => ['nullable', 'integer'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $search = addcslashes($request->string('search')->trim()->toString(), '%_\\');
        $digits = ltrim((string) preg_replace('/\D/', '', $search), '0');

        $leads = Lead::query()
            ->seenBy($this->currentStaff->get())
            ->with(LeadResource::DETAILS)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->boolean('open'), fn ($query) => $query->open())
            ->when($request->boolean('due'), fn ($query) => $query->dueBy($this->currentOrganization->get()->today())->orderBy('next_follow_up_on'))
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('assigned_staff_id'), fn ($query) => $query->where('assigned_staff_id', $request->integer('assigned_staff_id')))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->whereLike('full_name', "%{$search}%")
                ->when($digits !== '', fn ($query) => $query->orWhere('phone', 'like', "%{$digits}%"))))
            ->orderByDesc('id')
            ->paginate(50);

        return LeadResource::collection($leads);
    }

    /**
     * Add someone who asked about joining: 201. If their phone already has
     * an open or lost lead, this is added to it (a lost one is reopened)
     * and that lead comes back: 200, without its history when it is at a
     * branch the staff member doesn't work at. The member who sent them, if
     * one did, is their referral_code or referred_by_member_id (ADR 0076);
     * the first one recorded stays.
     */
    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', Lead::class);

        $request->validate([
            'full_name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', new ValidPhoneNumber],
            'email' => ['nullable', 'email', 'max:190'],
            'source' => ['required', Rule::in(self::values(LeadSource::forStaff()))],
            'interest' => ['nullable', 'string', 'max:500'],
            'branch_id' => ['nullable', 'integer', $this->aBranchTheyWorkAt()],
            'next_follow_up_on' => ['nullable', 'date_format:Y-m-d'],
            'assigned_staff_id' => ['nullable', 'integer', $this->aStaffMember()],
            ...WhoSentThem::rules(),
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $lead = WhoSentThem::in($request, fn (?Member $sentBy): Lead => Lead::add(
            $request->string('full_name')->toString(),
            PhoneNumber::of($request->string('phone')->toString()),
            LeadSource::from($request->string('source')->toString()),
            $this->branchIn($request),
            $this->currentStaff->get(),
            email: $this->textIn($request, 'email'),
            interest: $this->textIn($request, 'interest'),
            followUpOn: $this->dayIn($request),
            assignedTo: $this->assigneeIn($request),
            referredBy: $sentBy,
        ));

        $answer = Gate::allows('view', $lead) ? self::withHistory($lead) : new LeadResource($lead->load(LeadResource::DETAILS));

        return $answer->response()->setStatusCode($lead->wasRecentlyCreated ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * One lead, with its history, newest first.
     */
    public function show(Lead $lead): LeadResource
    {
        Gate::authorize('view', $lead);

        return self::withHistory($lead);
    }

    /**
     * Change the details that are sent, who follows the lead up
     * (assigned_staff_id, null for nobody) and when (next_follow_up_on,
     * null for no day). The phone stays: another number is another lead.
     * Follow-ups are only for open leads.
     */
    public function update(Request $request, Lead $lead): LeadResource
    {
        Gate::authorize('update', $lead);

        $request->validate([
            'full_name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190'],
            'source' => ['sometimes', 'required', Rule::in([...self::values(LeadSource::forStaff()), $lead->source->value])],
            'interest' => ['nullable', 'string', 'max:500'],
            'branch_id' => ['nullable', 'integer', Rule::in([...$this->currentStaff->get()->branchesWorkedAt()->modelKeys(), $lead->branch_id])],
            'next_follow_up_on' => ['nullable', 'date_format:Y-m-d'],
            'assigned_staff_id' => ['nullable', 'integer', $this->aStaffMember()],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        DB::transaction(function () use ($request, $lead): void {
            if ($request->hasAny(['full_name', 'email', 'source', 'interest', 'branch_id'])) {
                $lead->changeDetails(
                    $this->currentStaff->get(),
                    $request->has('full_name') ? $request->string('full_name')->toString() : $lead->full_name,
                    $request->has('email') ? $this->textIn($request, 'email') : $lead->email,
                    $request->has('source') ? LeadSource::from($request->string('source')->toString()) : $lead->source,
                    $request->has('interest') ? $this->textIn($request, 'interest') : $lead->interest,
                    $request->has('branch_id') ? $this->branchIn($request) : $lead->branch,
                );
                $lead->unsetRelation('branch');
            }

            if ($request->has('assigned_staff_id')) {
                $lead->assignTo($this->assigneeIn($request));
            }

            if ($request->has('next_follow_up_on')) {
                $lead->followUpOn($this->dayIn($request));
            }
        });

        return self::withHistory($lead);
    }

    /**
     * Log a call, visit or note, and when to follow up next, if sent. A
     * call or visit makes a new lead contacted.
     */
    public function note(Request $request, Lead $lead): JsonResponse
    {
        Gate::authorize('update', $lead);

        $request->validate([
            'kind' => ['required', Rule::in(self::values(LeadNoteKind::logged()))],
            'body' => ['required', 'string', 'max:1000'],
            'next_follow_up_on' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $lead->logNote(LeadNoteKind::from($request->string('kind')->toString()), $request->string('body')->toString(), $this->currentStaff->get(), $this->dayIn($request));

        return self::withHistory($lead)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * Give the lead a free trial from today at the branch, with a plan for
     * trials (for_trials on GET plans): they become a member, and their
     * member_id opens them in the app. One trial a phone number.
     */
    public function trial(Request $request, Lead $lead): JsonResponse
    {
        Gate::authorize('update', $lead);

        $request->validate([
            'branch_id' => ['required', 'integer', $this->aBranchTheyWorkAt()],
            'plan_id' => ['required', 'integer', Rule::exists(Plan::class, 'id')->where('organization_id', $this->currentOrganization->id())->whereNull('deleted_at')],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $lead->startTrial(
            $this->currentStaff->get(),
            Branch::query()->findOrFail($request->integer('branch_id')),
            Plan::query()->findOrFail($request->integer('plan_id')),
        );

        return self::withHistory($lead)->response()->setStatusCode(Response::HTTP_CREATED);
    }

    /**
     * The lead won't join, with the reason why.
     */
    public function lose(Request $request, Lead $lead): LeadResource
    {
        Gate::authorize('update', $lead);

        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $lead->lose($request->string('reason')->toString(), $this->currentStaff->get());

        return self::withHistory($lead);
    }

    /**
     * Follow a lost lead up again.
     */
    public function reopen(Lead $lead): LeadResource
    {
        Gate::authorize('update', $lead);

        $lead->reopen($this->currentStaff->get());

        return self::withHistory($lead);
    }

    private static function withHistory(Lead $lead): LeadResource
    {
        return new LeadResource($lead->refresh()->load([...LeadResource::DETAILS, 'notes' => fn ($query) => $query->with('staff.user')->orderByDesc('id')]));
    }

    /**
     * @param  list<LeadSource>|list<LeadNoteKind>  $cases
     * @return list<string>
     */
    private static function values(array $cases): array
    {
        return array_map(fn (LeadSource|LeadNoteKind $case): string => $case->value, $cases);
    }

    private function aBranchTheyWorkAt(): object
    {
        return Rule::in($this->currentStaff->get()->branchesWorkedAt()->modelKeys());
    }

    private function aStaffMember(): object
    {
        return Rule::exists(Staff::class, 'id')->where('organization_id', $this->currentOrganization->id())->whereNull('deleted_at');
    }

    private function branchIn(Request $request): ?Branch
    {
        return $request->filled('branch_id') ? Branch::query()->findOrFail($request->integer('branch_id')) : null;
    }

    private function assigneeIn(Request $request): ?Staff
    {
        return $request->filled('assigned_staff_id') ? Staff::query()->findOrFail($request->integer('assigned_staff_id')) : null;
    }

    private function dayIn(Request $request): ?CarbonImmutable
    {
        return $request->filled('next_follow_up_on') ? CarbonImmutable::parse($request->string('next_follow_up_on')->toString()) : null;
    }

    private function textIn(Request $request, string $field): ?string
    {
        return $request->filled($field) ? $request->string($field)->toString() : null;
    }
}

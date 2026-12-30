<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Group classes in the staff app (ADR 0055), as in the panel: class types,
 * the weekly timetable, the classes with who is booked, booking members,
 * taking attendance, and changing or cancelling a class. Staff see the
 * classes at their branches; a trainer only those they teach.
 */
class ClassesController extends Controller
{
    /**
     * The gym's class types, with the plans they are in.
     */
    public function types(): JsonResponse
    {
        Gate::authorize('viewAny', ClassType::class);

        return response()->json(['data' => ClassType::query()->with('plans')->orderBy('name')->get()->map(fn (ClassType $classType): array => [
            'id' => $classType->id,
            'name' => $classType->name,
            'description' => $classType->description,
            'in_every_plan' => $classType->in_every_plan,
            'plan_ids' => $classType->in_every_plan ? [] : $classType->plans->modelKeys(),
        ])->all()]);
    }

    /**
     * The weekly timetable at the staff member's branches: slots still on it,
     * or ?stopped=1 for those taken off.
     */
    public function schedules(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('viewAny', ClassSchedule::class);
        $request->validate(['stopped' => ['nullable', 'boolean']]);
        $branchIds = $currentStaff->get()->limitedToBranchIds();
        $today = $currentOrganization->get()->today();

        $schedules = ClassSchedule::query()
            ->when($branchIds !== null, fn ($query) => $query->whereIn('branch_id', $branchIds))
            ->when($request->boolean('stopped'), fn ($query) => $query->where(fn ($query) => $query->whereNotNull('stopped_at')->orWhere('ends_on', '<', $today->toDateString())), fn ($query) => $query->running($today))
            ->with(['classType', 'branch', 'trainer.user'])
            ->orderBy('weekday')
            ->orderBy('starts_at')
            ->get();

        return response()->json(['data' => $schedules->map(fn (ClassSchedule $schedule): array => self::schedule($schedule))->all()]);
    }

    /**
     * Put a weekly class on the timetable: `class_type_id`, `branch_id`,
     * `trainer_staff_id` (optional), `weekday` (1 is Monday), `starts_at`
     * ("18:00"), `minutes`, `capacity`, `room`, `starts_on` and `ends_on`.
     * Its classes for two weeks are made at once.
     */
    public function addSchedule(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('create', ClassSchedule::class);
        $staff = $currentStaff->get();

        $request->validate([
            'class_type_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer', Rule::in($staff->branchesWorkedAt()->modelKeys())],
            'trainer_staff_id' => ['nullable', 'integer'],
            'weekday' => ['required', 'integer', 'between:1,7'],
            'starts_at' => ['required', 'date_format:H:i'],
            'minutes' => ['required', 'integer'],
            'capacity' => ['required', 'integer'],
            'room' => ['nullable', 'string', 'max:100'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d'],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $schedule = ClassSchedule::start(
            ClassType::query()->findOrFail($request->integer('class_type_id')),
            Branch::query()->findOrFail($request->integer('branch_id')),
            $request->filled('trainer_staff_id') ? Staff::query()->findOrFail($request->integer('trainer_staff_id')) : null,
            $request->integer('weekday'),
            $request->string('starts_at')->toString(),
            $request->integer('minutes'),
            $request->integer('capacity'),
            $request->input('room'),
            $request->filled('starts_on') ? CarbonImmutable::parse($request->string('starts_on')->toString()) : $currentOrganization->get()->today(),
            $request->filled('ends_on') ? CarbonImmutable::parse($request->string('ends_on')->toString()) : null,
            $staff,
            CarbonImmutable::now(),
        );

        return response()->json(['data' => self::schedule($schedule->load(['classType', 'branch', 'trainer.user']))], Response::HTTP_CREATED);
    }

    /**
     * Take a slot off the timetable, cancelling its classes still to come.
     */
    public function stopSchedule(ClassSchedule $classSchedule, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('stop', $classSchedule);
        $classSchedule->stop($currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => self::schedule($classSchedule->refresh()->load(['classType', 'branch', 'trainer.user']))]);
    }

    /**
     * Classes by time, 50 a page: ?from= and ?to= (days where the gym is;
     * today on by default), ?branch_id=, ?class_type_id=, ?trainer_id=,
     * ?cancelled=0|1.
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('viewAny', GroupClass::class);

        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'branch_id' => ['nullable', 'integer'],
            'class_type_id' => ['nullable', 'integer'],
            'trainer_id' => ['nullable', 'integer'],
            'cancelled' => ['nullable', 'boolean'],
        ]);

        $gym = $currentOrganization->get();
        $from = $request->filled('from') ? $request->string('from')->toString() : $gym->today()->toDateString();

        $page = GroupClass::query()
            ->seenBy($currentStaff->get())
            ->withPlaceCounts()
            ->where('starts_at', '>=', CarbonImmutable::parse($from, $gym->timezone)->utc())
            ->when($request->filled('to'), fn ($query) => $query->where('starts_at', '<', CarbonImmutable::parse($request->string('to')->toString(), $gym->timezone)->addDay()->utc()))
            ->when($request->filled('branch_id'), fn ($query) => $query->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('class_type_id'), fn ($query) => $query->where('class_type_id', $request->integer('class_type_id')))
            ->when($request->filled('trainer_id'), fn ($query) => $query->where('trainer_staff_id', $request->integer('trainer_id')))
            ->when($request->filled('cancelled'), fn ($query) => $request->boolean('cancelled') ? $query->whereNotNull('cancelled_at') : $query->whereNull('cancelled_at'))
            ->with(['classType', 'branch', 'trainer.user'])
            ->orderBy('starts_at')
            ->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn (GroupClass $groupClass): array => self::groupClass($groupClass))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * One class, with its members: booked, waiting (in order), came and no-show.
     */
    public function show(GroupClass $groupClass): JsonResponse
    {
        Gate::authorize('view', $groupClass);

        return response()->json(['data' => self::withBookings($groupClass)]);
    }

    /**
     * Add a one-off class: `class_type_id`, `branch_id`, `trainer_staff_id`,
     * `starts_at` with the gym's offset, `minutes`, `capacity` and `room`.
     */
    public function store(Request $request, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('create', GroupClass::class);

        $request->validate([
            'class_type_id' => ['required', 'integer'],
            'branch_id' => ['required', 'integer', Rule::in($currentStaff->get()->branchesWorkedAt()->modelKeys())],
            'trainer_staff_id' => ['nullable', 'integer'],
            'starts_at' => ['required', 'date_format:Y-m-d\TH:i:sP'],
            'minutes' => ['required', 'integer'],
            'capacity' => ['required', 'integer'],
            'room' => ['nullable', 'string', 'max:100'],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $groupClass = GroupClass::addOneOff(
            ClassType::query()->findOrFail($request->integer('class_type_id')),
            Branch::query()->findOrFail($request->integer('branch_id')),
            $request->filled('trainer_staff_id') ? Staff::query()->findOrFail($request->integer('trainer_staff_id')) : null,
            CarbonImmutable::parse($request->string('starts_at')->toString()),
            $request->integer('minutes'),
            $request->integer('capacity'),
            $request->input('room'),
            CarbonImmutable::now(),
        );

        return response()->json(['data' => self::withBookings($groupClass)], Response::HTTP_CREATED);
    }

    /**
     * Change one class: any of `trainer_staff_id` (null for none),
     * `starts_at`, `minutes`, `capacity`, `room`. Booked members are told
     * when it moves or its trainer changes.
     */
    public function update(Request $request, GroupClass $groupClass): JsonResponse
    {
        Gate::authorize('update', $groupClass);

        $request->validate([
            'trainer_staff_id' => ['nullable', 'integer'],
            'starts_at' => ['nullable', 'date_format:Y-m-d\TH:i:sP'],
            'minutes' => ['nullable', 'integer'],
            'capacity' => ['nullable', 'integer'],
            'room' => ['nullable', 'string', 'max:100'],
        ]);

        $trainerId = $request->has('trainer_staff_id') ? $request->input('trainer_staff_id') : $groupClass->trainer_staff_id;

        $groupClass->change(
            $trainerId === null ? null : Staff::query()->findOrFail((int) $trainerId),
            $request->filled('starts_at') ? CarbonImmutable::parse($request->string('starts_at')->toString()) : $groupClass->starts_at,
            $request->filled('minutes') ? $request->integer('minutes') : $groupClass->minutes,
            $request->filled('capacity') ? $request->integer('capacity') : $groupClass->capacity,
            $request->has('room') ? $request->input('room') : $groupClass->room,
            CarbonImmutable::now(),
        );

        return response()->json(['data' => self::withBookings($groupClass->refresh())]);
    }

    /**
     * Cancel the class, with a `reason`; its booked and waiting members are told.
     */
    public function cancel(Request $request, GroupClass $groupClass, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('update', $groupClass);
        $request->validate(['reason' => ['required', 'string', 'max:500']]);
        $groupClass->cancel($currentStaff->get(), $request->string('reason')->toString(), CarbonImmutable::now());

        return response()->json(['data' => self::withBookings($groupClass->refresh())]);
    }

    /**
     * Book a member a place (`member_id`), or the waiting list when full.
     */
    public function book(Request $request, GroupClass $groupClass, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('run', $groupClass);
        $request->validate(['member_id' => ['required', 'integer']]);
        $groupClass->book(Member::query()->findOrFail($request->integer('member_id')), $currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => self::withBookings($groupClass->refresh())], Response::HTTP_CREATED);
    }

    /**
     * Give up a member's place; a freed place goes to the first waiting. Too
     * late to be free, the member is charged the booking's `cancel_fee_now`
     * unless `charge_fee` is false (ADR 0087).
     */
    public function cancelBooking(Request $request, ClassBooking $classBooking, CurrentStaff $currentStaff): JsonResponse
    {
        $groupClass = $classBooking->groupClass()->firstOrFail();
        Gate::authorize('run', $groupClass);
        $request->validate(['charge_fee' => ['sometimes', 'boolean']]);
        MissedFees::cancelAsStaff($classBooking, $currentStaff->get(), $request->boolean('charge_fee', true), CarbonImmutable::now());

        return response()->json(['data' => self::withBookings($groupClass->refresh())]);
    }

    /**
     * Mark that the member came (`attended`) or didn't (`no_show`), once the class has started.
     */
    public function mark(Request $request, ClassBooking $classBooking, CurrentStaff $currentStaff): JsonResponse
    {
        $groupClass = $classBooking->groupClass()->firstOrFail();
        Gate::authorize('run', $groupClass);
        $request->validate(['status' => ['required', Rule::in([ClassBookingStatus::Attended->value, ClassBookingStatus::NoShow->value])]]);
        $classBooking->mark(ClassBookingStatus::from($request->string('status')->toString()), $currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => self::withBookings($groupClass->refresh())]);
    }

    /**
     * Mark everyone still only booked a no-show, once the class has started.
     */
    public function markTheRestNoShow(GroupClass $groupClass, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('run', $groupClass);
        $groupClass->markTheRestNoShow($currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => self::withBookings($groupClass->refresh())]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function schedule(ClassSchedule $schedule): array
    {
        return [
            'id' => $schedule->id,
            'class_type' => ['id' => $schedule->class_type_id, 'name' => (string) $schedule->classType?->name],
            'branch' => ['id' => $schedule->branch_id, 'name' => (string) $schedule->branch?->name],
            'trainer' => $schedule->trainer_staff_id === null ? null : ['id' => $schedule->trainer_staff_id, 'name' => (string) $schedule->trainer?->user?->name],
            'weekday' => $schedule->weekday,
            'starts_at' => substr($schedule->starts_at, 0, 5),
            'minutes' => $schedule->minutes,
            'capacity' => $schedule->capacity,
            'room' => $schedule->room,
            'starts_on' => $schedule->starts_on->toDateString(),
            'ends_on' => $schedule->ends_on?->toDateString(),
            'stopped' => $schedule->stopped_at !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function groupClass(GroupClass $groupClass): array
    {
        return [
            'id' => $groupClass->id,
            'class_type' => ['id' => $groupClass->class_type_id, 'name' => (string) $groupClass->classType?->name],
            'branch' => ['id' => $groupClass->branch_id, 'name' => (string) $groupClass->branch?->name],
            'trainer' => $groupClass->trainer_staff_id === null ? null : ['id' => $groupClass->trainer_staff_id, 'name' => (string) $groupClass->trainer?->user?->name],
            'starts_at' => $groupClass->starts_at->setTimezone(app(CurrentOrganization::class)->get()->timezone)->toIso8601String(),
            'minutes' => $groupClass->minutes,
            'capacity' => $groupClass->capacity,
            'booked' => $groupClass->bookedCount(),
            'waiting' => $groupClass->waitingCount(),
            'room' => $groupClass->room,
            'class_schedule_id' => $groupClass->class_schedule_id,
            'cancelled' => $groupClass->cancelled_at === null ? null : ['at' => $groupClass->cancelled_at->toIso8601String(), 'reason' => $groupClass->cancel_reason],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function withBookings(GroupClass $groupClass): array
    {
        $groupClass->load(['classType', 'branch', 'trainer.user', 'bookings' => fn ($query) => $query->where('status', '<>', ClassBookingStatus::Cancelled)->orderBy('id')->with('member')]);

        return [
            ...self::groupClass($groupClass),
            'bookings' => $groupClass->bookings->map(fn (ClassBooking $booking): array => [
                'id' => $booking->id,
                'member' => ['id' => $booking->member_id, 'full_name' => (string) $booking->member?->full_name, 'phone' => (string) $booking->member?->phone],
                'status' => $booking->status,
                'in_the_app' => $booking->booked_by_staff_id === null,
                'cancel_fee_now' => $booking->setRelation('groupClass', $groupClass)->feeToCancelAt(CarbonImmutable::now()),
            ])->all(),
        ];
    }
}

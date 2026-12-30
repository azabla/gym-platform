<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Shifts\Rota;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ShiftDetails;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * The rota in the staff app (ADR 0079), as in the panel: owners and managers
 * set people's weeks, change days and give time off; accountants look; and
 * everyone sees their own shifts. Trainers' weeks and time off are set with
 * their Trainer hours. What the rota's rules refuse is a 422 on the field.
 */
class RotaController extends Controller
{
    /** How many days back their own shifts are given. */
    private const DAYS_BACK = 62;

    public function __construct(private CurrentStaff $currentStaff, private CurrentOrganization $currentOrganization) {}

    /**
     * A week of the rota, the one ?day=YYYY-MM-DD is in (this week by
     * default), at the staff member's branches or ?branch_id=: each person
     * with their shifts, those taken off the rota in the state `off`, the
     * `minutes` they come to and their time off in the week. Shifts are made
     * until `last_day`.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Shift::class);
        $staff = $this->currentStaff->get();
        $theirBranchIds = $staff->branchesWorkedAt()->modelKeys();
        $request->validate([
            'day' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', Rule::in($theirBranchIds)],
        ]);

        $gym = $this->currentOrganization->get();
        $chosen = $request->filled('branch_id') ? [$request->integer('branch_id')] : null;
        $monday = CarbonImmutable::parse($request->filled('day') ? $request->string('day')->toString() : $gym->today()->toDateString())->startOfWeek(CarbonImmutable::MONDAY);
        $sunday = $monday->addDays(6);

        $people = Staff::query()
            ->atAnyOfBranches($chosen ?? $staff->limitedToBranchIds())
            ->with('user')
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id'))
            ->get();
        $shifts = Shift::query()->with(['branch', 'swappedWith.user'])
            ->onDays($monday, $sunday)
            ->whereIn('branch_id', $chosen ?? $theirBranchIds)
            ->orderBy('starts_at')
            ->get()
            ->toBase();
        $standings = ShiftStandings::of($gym, $shifts, CarbonImmutable::now());
        $shiftsBy = $shifts->groupBy('staff_id');
        $timeOffBy = $this->timeOffIn($monday, $sunday, $people->toBase());

        return response()->json([
            'starts_on' => $monday->toDateString(),
            'ends_on' => $sunday->toDateString(),
            'last_day' => Rota::lastDay($gym)->toDateString(),
            'data' => $people->map(fn (Staff $person): array => [
                'staff' => ['id' => $person->id, 'name' => (string) $person->user?->name, 'role' => $person->role->value],
                'minutes' => (int) ($shiftsBy->get($person->id) ?? new Collection)->whereNull('taken_off_at')->sum(fn (Shift $shift): int => $shift->minutes()),
                'shifts' => ($shiftsBy->get($person->id) ?? new Collection)
                    ->map(fn (Shift $shift): array => ShiftDetails::of($shift, $standings[$shift->id], $gym->timezone))->values()->all(),
                'time_off' => $timeOffBy[$person->id] ?? [],
            ])->values()->all(),
        ]);
    }

    /**
     * The signed-in staff member's own shifts, soonest first, on the days
     * from ?from= (today by default, up to 62 days back) to ?to= (as far
     * ahead as shifts are made).
     */
    public function mine(Request $request): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $gym = $this->currentOrganization->get();
        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$gym->today()->subDays(self::DAYS_BACK)->toDateString()],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
        ]);

        $shifts = Shift::query()->with(['branch', 'swappedWith.user'])
            ->where('staff_id', $this->currentStaff->get()->id)
            ->onTheRota()
            ->onDays($this->dayIn($request, 'from') ?? $gym->today(), $this->dayIn($request, 'to') ?? Rota::lastDay($gym))
            ->orderBy('starts_at')
            ->get()
            ->toBase();
        $standings = ShiftStandings::of($gym, $shifts, CarbonImmutable::now());

        return response()->json([
            'data' => $shifts->map(fn (Shift $shift): array => ShiftDetails::of($shift, $standings[$shift->id], $gym->timezone))->values()->all(),
        ]);
    }

    /**
     * The hours the person usually works: windows of `weekday` (1 is
     * Monday), `branch_id`, `starts_at` and `ends_at` ("07:00", the gym's
     * time; earlier than the start means the next morning).
     */
    public function week(Staff $staff): JsonResponse
    {
        Gate::authorize('manage', [Shift::class, $staff]);

        return response()->json(['data' => self::weekOf($staff)]);
    }

    /**
     * Replace the person's week with `hours`, a list of windows as above, or
     * an empty one. Their shifts to come are made from it, except on days
     * changed by hand, and they are told.
     */
    public function setWeek(Request $request, Staff $staff): JsonResponse
    {
        Gate::authorize('manage', [Shift::class, $staff]);
        $request->validate([
            'hours' => ['present', 'array', 'max:50'],
            'hours.*.weekday' => ['required', 'integer', 'between:1,7'],
            ...self::windowRules('hours'),
        ]);

        $week = [];

        foreach (array_values((array) $request->input('hours')) as $window) {
            $week[] = ['weekday' => (int) $window['weekday'], ...self::windowIn($window)];
        }

        StaffHour::setFor($staff, $week, $this->currentStaff->get(), CarbonImmutable::now());

        return response()->json(['data' => self::weekOf($staff)]);
    }

    /**
     * What the person works on one `day` alone: `shifts`, a list of
     * `branch_id`, `starts_at` and `ends_at` as above, empty when they don't
     * work, with an optional `note`. Shifts that have started stay. Answers
     * with the day's shifts.
     */
    public function setDay(Request $request, Staff $staff): JsonResponse
    {
        Gate::authorize('manage', [Shift::class, $staff]);
        $request->validate([
            'day' => ['required', 'date_format:Y-m-d'],
            'shifts' => ['present', 'array', 'max:10'],
            ...self::windowRules('shifts'),
            'note' => ['nullable', 'string', 'max:200'],
        ]);

        $gym = $this->currentOrganization->get();
        $day = CarbonImmutable::parse($request->string('day')->toString());
        $windows = array_map(self::windowIn(...), array_values((array) $request->input('shifts')));
        Shift::setDay($staff, $day, $windows, $request->input('note'), $this->currentStaff->get(), CarbonImmutable::now());

        $shifts = Shift::query()->with(['branch', 'swappedWith.user'])->where('staff_id', $staff->id)->onTheRota()->onDays($day, $day)->orderBy('starts_at')->get()->toBase();
        $standings = ShiftStandings::of($gym, $shifts, CarbonImmutable::now());

        return response()->json([
            'data' => $shifts->map(fn (Shift $shift): array => ShiftDetails::of($shift, $standings[$shift->id], $gym->timezone))->values()->all(),
        ]);
    }

    /**
     * Give the person days off, `starts_on` to `ends_on`, both included,
     * with a `kind` (annual, sick, unpaid or other, which it is when left
     * out) and an optional `reason`, seen by those who manage them. Their shifts
     * on them go; days gone by, up to 31 back, no longer count as missed,
     * which a manager can't do for themselves.
     */
    public function addTimeOff(Request $request, Staff $staff): JsonResponse
    {
        Gate::authorize('manage', [Shift::class, $staff]);
        $request->validate([
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:200'],
            'kind' => ['nullable', Rule::enum(LeaveKind::class)],
        ]);

        $startsOn = CarbonImmutable::parse($request->string('starts_on')->toString());
        $this->authorizeDaysGoneBy($staff, $startsOn);

        $timeOff = StaffTimeOff::add(
            $staff,
            $startsOn,
            CarbonImmutable::parse($request->string('ends_on')->toString()),
            $request->input('reason'),
            $this->currentStaff->get(),
            CarbonImmutable::now(),
            $request->enum('kind', LeaveKind::class) ?? LeaveKind::Other,
        );

        return response()->json(['data' => self::describe($timeOff->id, $timeOff->starts_on, $timeOff->ends_on, $timeOff->reason, $timeOff->kind)], Response::HTTP_CREATED);
    }

    /**
     * Remove the time off: they work on those days again, as their week
     * says.
     */
    public function removeTimeOff(StaffTimeOff $timeOff): Response
    {
        $person = $timeOff->staff()->firstOrFail();
        Gate::authorize('manage', [Shift::class, $person]);
        $this->authorizeDaysGoneBy($person, $timeOff->starts_on);
        $timeOff->remove($this->currentStaff->get(), CarbonImmutable::now());

        return response()->noContent();
    }

    /**
     * Take a shift off the rota, with an optional `note`: they aren't
     * expected, or no longer count as missing or late.
     */
    public function takeOff(Request $request, Shift $shift): JsonResponse
    {
        $this->authorizeFor($shift);
        $request->validate(['note' => ['nullable', 'string', 'max:200']]);
        $shift->takeOff($request->input('note'), $this->currentStaff->get(), CarbonImmutable::now());

        return $this->answerWith($shift);
    }

    /**
     * Undo what was changed by hand: a day to come follows their week again,
     * so its shifts may have new ids, and one that has started and was taken
     * off is put back.
     */
    public function undo(Shift $shift): Response
    {
        $this->authorizeFor($shift);
        $shift->undoChange($this->currentStaff->get(), CarbonImmutable::now());

        return response()->noContent();
    }

    /**
     * Days gone by change what counts of someone's hours, so they need more
     * than managing the person.
     */
    private function authorizeDaysGoneBy(Staff $person, CarbonImmutable $firstDay): void
    {
        if ($firstDay->toDateString() < $this->currentOrganization->get()->today()->toDateString()) {
            Gate::authorize('correct', [Shift::class, $person]);
        }
    }

    private function authorizeFor(Shift $shift): void
    {
        abort_unless($this->currentStaff->get()->worksAtEach([$shift->branch_id]), Response::HTTP_FORBIDDEN);
        Gate::authorize($shift->hasStarted(CarbonImmutable::now()) ? 'correct' : 'manage', [Shift::class, $shift->staff()->firstOrFail()]);
    }

    private function answerWith(Shift $shift): JsonResponse
    {
        $gym = $this->currentOrganization->get();

        return response()->json(['data' => ShiftDetails::of($shift->load(['branch', 'swappedWith.user']), ShiftStandings::on($gym, $shift, CarbonImmutable::now()), $gym->timezone)]);
    }

    /**
     * Everyone's time off in the days, by staff id: with its reason and
     * kind for those who manage the person. A trainer's is their Trainer
     * hours' time off, so its id is one of those.
     *
     * @param  Collection<int, Staff>  $people
     * @return array<int, list<array{id: int, starts_on: string, ends_on: string, reason: string|null, kind: string|null}>>
     */
    private function timeOffIn(CarbonImmutable $firstDay, CarbonImmutable $lastDay, Collection $people): array
    {
        $people = $people->keyBy('id');
        $sees = fn (int $staffId): bool => $people->has($staffId) && Gate::allows('manage', [Shift::class, $people->get($staffId)]);
        $timeOff = [];

        foreach (StaffTimeOff::query()->overlapping($firstDay, $lastDay)->orderBy('starts_on')->get() as $days) {
            $isSeen = $sees((int) $days->staff_id);
            $timeOff[(int) $days->staff_id][] = self::describe($days->id, $days->starts_on, $days->ends_on, $isSeen ? $days->reason : null, $isSeen ? $days->kind : null);
        }

        foreach (TrainerTimeOff::query()->where('starts_on', '<=', $lastDay->toDateString())->where('ends_on', '>=', $firstDay->toDateString())->orderBy('starts_on')->get() as $days) {
            $isSeen = $sees((int) $days->trainer_staff_id);
            $timeOff[(int) $days->trainer_staff_id][] = self::describe($days->id, $days->starts_on, $days->ends_on, $isSeen ? $days->reason : null, $isSeen ? $days->kind : null);
        }

        return $timeOff;
    }

    /**
     * @return array{id: int, starts_on: string, ends_on: string, reason: string|null, kind: string|null}
     */
    private static function describe(int $id, CarbonImmutable $startsOn, CarbonImmutable $endsOn, ?string $reason, ?LeaveKind $kind): array
    {
        return ['id' => $id, 'starts_on' => $startsOn->toDateString(), 'ends_on' => $endsOn->toDateString(), 'reason' => $reason, 'kind' => $kind?->value];
    }

    /**
     * @return list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>
     */
    private static function weekOf(Staff $staff): array
    {
        return array_map(fn (array $hour): array => ['weekday' => $hour['weekday'], ...self::windowIn($hour)], StaffHour::weekOf($staff));
    }

    /**
     * @return array<string, list<string>>
     */
    private static function windowRules(string $list): array
    {
        return [
            "{$list}.*.branch_id" => ['required', 'integer'],
            "{$list}.*.starts_at" => ['required', 'date_format:H:i'],
            "{$list}.*.ends_at" => ['required', 'date_format:H:i'],
        ];
    }

    /**
     * @param  array<string, mixed>  $window
     * @return array{branch_id: int, starts_at: string, ends_at: string}
     */
    private static function windowIn(array $window): array
    {
        return [
            'branch_id' => (int) $window['branch_id'],
            'starts_at' => substr((string) $window['starts_at'], 0, 5),
            'ends_at' => substr((string) $window['ends_at'], 0, 5),
        ];
    }

    private function dayIn(Request $request, string $field): ?CarbonImmutable
    {
        return $request->filled($field) ? CarbonImmutable::parse($request->string($field)->toString()) : null;
    }
}

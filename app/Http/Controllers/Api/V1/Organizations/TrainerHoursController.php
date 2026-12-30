<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Trainers' working hours and time off in the staff app (ADR 0054), as on the
 * panel's Trainer hours: every staff member sees them; owners and managers
 * set hours; a trainer adds and removes their own time off.
 */
class TrainerHoursController extends Controller
{
    /**
     * The trainer's week: windows of `weekday` (1 is Monday), `branch_id`,
     * `starts_at` and `ends_at` ("07:00", the gym's time). Empty means they
     * can be booked whenever the branch is open.
     */
    public function show(Staff $trainer): JsonResponse
    {
        Gate::authorize('viewAny', TrainerHour::class);
        abort_unless($trainer->role === StaffRole::Trainer, Response::HTTP_NOT_FOUND);

        return response()->json(['data' => self::weekOf($trainer)]);
    }

    /**
     * Replace the trainer's week with `hours`, a list of windows as above.
     * Windows out of order, at a branch they don't work at, or overlapping
     * are a 422 on `hours`.
     */
    public function update(Request $request, Staff $trainer): JsonResponse
    {
        abort_unless($trainer->role === StaffRole::Trainer, Response::HTTP_NOT_FOUND);
        Gate::authorize('setFor', [TrainerHour::class, $trainer]);

        $request->validate([
            'hours' => ['present', 'array', 'max:50'],
            'hours.*.weekday' => ['required', 'integer', 'between:1,7'],
            'hours.*.branch_id' => ['required', 'integer'],
            'hours.*.starts_at' => ['required', 'date_format:H:i'],
            'hours.*.ends_at' => ['required', 'date_format:H:i'],
        ]);

        /** @var list<array{weekday: int|string, branch_id: int|string, starts_at: string, ends_at: string}> $hours */
        $hours = $request->input('hours');

        TrainerHour::setFor($trainer, array_map(fn (array $window): array => [
            'weekday' => (int) $window['weekday'],
            'branch_id' => (int) $window['branch_id'],
            'starts_at' => $window['starts_at'],
            'ends_at' => $window['ends_at'],
        ], $hours));

        return response()->json(['data' => self::weekOf($trainer)]);
    }

    /**
     * Time off not over yet, soonest first; ?trainer_id= for one trainer's.
     * A trainer sees their own. The reason and kind are for the trainer and
     * those who manage them.
     */
    public function timeOff(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('viewAny', TrainerTimeOff::class);
        $request->validate(['trainer_id' => ['nullable', 'integer']]);
        $staff = $currentStaff->get();

        $timeOff = TrainerTimeOff::query()
            ->fromDay($currentOrganization->get()->today())
            ->when($staff->role === StaffRole::Trainer, fn ($query) => $query->where('trainer_staff_id', $staff->id))
            ->when($request->filled('trainer_id'), fn ($query) => $query->where('trainer_staff_id', $request->integer('trainer_id')))
            ->with('trainer')
            ->orderBy('starts_on')
            ->get();

        return response()->json(['data' => $timeOff->map(fn (TrainerTimeOff $timeOff): array => self::describe($timeOff))->all()]);
    }

    /**
     * Give a trainer time off: `trainer_staff_id`, `starts_on`, `ends_on`
     * (both included, from today). A trainer asks for their own with
     * `leave-requests` instead (ADR 0085). It has a `kind` (annual, sick, unpaid or other,
     * which it is when left out) and an optional `reason`. Sessions booked
     * or asked for on those days are cancelled, and their members told;
     * `cancelled_sessions` says how many.
     */
    public function addTimeOff(Request $request, CurrentStaff $currentStaff): JsonResponse
    {
        $request->validate([
            'trainer_staff_id' => ['required', 'integer'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d'],
            'reason' => ['nullable', 'string', 'max:200'],
            'kind' => ['nullable', Rule::enum(LeaveKind::class)],
        ]);

        $trainer = Staff::query()->where('role', StaffRole::Trainer)->findOrFail($request->integer('trainer_staff_id'));
        Gate::authorize('addFor', [TrainerTimeOff::class, $trainer]);

        $startsOn = CarbonImmutable::parse($request->string('starts_on')->toString());
        $endsOn = CarbonImmutable::parse($request->string('ends_on')->toString());
        $cancelled = $endsOn->lessThan($startsOn) ? 0 : TrainerTimeOff::sessionsDuring($trainer, $startsOn, $endsOn)->count();
        $timeOff = TrainerTimeOff::add($trainer, $startsOn, $endsOn, $request->input('reason'), $currentStaff->get(), CarbonImmutable::now(), $request->enum('kind', LeaveKind::class) ?? LeaveKind::Other);

        return response()->json(['data' => [...self::describe($timeOff), 'cancelled_sessions' => $cancelled]], Response::HTTP_CREATED);
    }

    public function removeTimeOff(TrainerTimeOff $timeOff): Response
    {
        Gate::authorize('delete', $timeOff);
        $timeOff->remove();

        return response()->noContent();
    }

    /**
     * @return list<array{weekday: int, branch_id: int, starts_at: string, ends_at: string}>
     */
    private static function weekOf(Staff $trainer): array
    {
        return TrainerHour::query()->where('trainer_staff_id', $trainer->id)->orderBy('weekday')->orderBy('starts_at')->get()
            ->map(fn (TrainerHour $hour): array => [
                'weekday' => $hour->weekday,
                'branch_id' => $hour->branch_id,
                'starts_at' => substr($hour->starts_at, 0, 5),
                'ends_at' => substr($hour->ends_at, 0, 5),
            ])
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, trainer_staff_id: int, starts_on: string, ends_on: string, reason: string|null, kind: string|null}
     */
    private static function describe(TrainerTimeOff $timeOff): array
    {
        $isSeen = Gate::allows('seeReason', $timeOff);

        return [
            'id' => $timeOff->id,
            'trainer_staff_id' => $timeOff->trainer_staff_id,
            'starts_on' => $timeOff->starts_on->toDateString(),
            'ends_on' => $timeOff->ends_on->toDateString(),
            'reason' => $isSeen ? $timeOff->reason : null,
            'kind' => $isSeen ? $timeOff->kind?->value : null,
        ];
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\HoursWorked;
use App\Domains\Shifts\Standings\StaffHours;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * What staff worked in a month (ADR 0079), as on the panel's Hours worked:
 * everyone's at their branches for owners, managers and accountants, and
 * each staff member's own. Hours only, never pay.
 */
class StaffHoursController extends Controller
{
    /**
     * Each person's hours in ?month=YYYY-MM (this month by default), at the
     * staff member's branches or ?branch_id=: shifts that are over, and in
     * minutes what was planned, worked and extra, and how late or early.
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('viewAny', ClockIn::class);
        $staff = $currentStaff->get();
        $request->validate(['branch_id' => ['nullable', 'integer', Rule::in($staff->branchesWorkedAt()->modelKeys())]]);

        $gym = $currentOrganization->get();
        $month = $this->monthIn($request, $gym->today());
        $branchIds = $request->filled('branch_id') ? [$request->integer('branch_id')] : $staff->limitedToBranchIds();
        $hours = StaffHours::between($gym, $month, $month->endOfMonth()->startOfDay(), $branchIds, CarbonImmutable::now());

        return response()->json([
            'month' => $month->format('Y-m'),
            'data' => StaffHours::people($branchIds, $hours)->with('user')->get()->map(fn (Staff $person): array => [
                'staff' => ['id' => $person->id, 'name' => (string) $person->user?->name, 'role' => $person->role->value, 'archived' => $person->trashed()],
                ...self::figures($hours[$person->id] ?? new HoursWorked),
            ])->values()->all(),
        ]);
    }

    /**
     * The signed-in staff member's own hours in ?month=YYYY-MM, at every
     * branch.
     */
    public function mine(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $gym = $currentOrganization->get();
        $month = $this->monthIn($request, $gym->today());
        $staffId = $currentStaff->get()->id;

        return response()->json([
            'month' => $month->format('Y-m'),
            'data' => self::figures(StaffHours::between($gym, $month, $month->endOfMonth()->startOfDay(), null, CarbonImmutable::now(), $staffId)[$staffId] ?? new HoursWorked),
        ]);
    }

    private function monthIn(Request $request, CarbonImmutable $today): CarbonImmutable
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        return $request->filled('month') ? CarbonImmutable::parse($request->string('month')->toString().'-01') : $today->startOfMonth();
    }

    /**
     * @return array{shifts: int, planned_minutes: int, worked_minutes: int, extra_minutes: int, times_late: int, late_minutes: int, times_left_early: int, early_minutes: int, missed: int, to_check: int}
     */
    private static function figures(HoursWorked $hours): array
    {
        return [
            'shifts' => $hours->shifts,
            'planned_minutes' => $hours->plannedMinutes,
            'worked_minutes' => $hours->workedMinutes,
            'extra_minutes' => $hours->extraMinutes,
            'times_late' => $hours->timesLate,
            'late_minutes' => $hours->lateMinutes,
            'times_left_early' => $hours->timesLeftEarly,
            'early_minutes' => $hours->earlyMinutes,
            'missed' => $hours->missed,
            'to_check' => $hours->toCheck,
        ];
    }
}

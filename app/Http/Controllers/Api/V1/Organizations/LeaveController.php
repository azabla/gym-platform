<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Leave\LeaveBalance;
use App\Domains\Shifts\Leave\LeaveBalances;
use App\Domains\Shifts\Models\LeaveAllowance;
use App\Domains\Shifts\Models\LeaveDay;
use App\Domains\Shifts\Models\Shift;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Days of leave in the staff app (ADR 0085), as on the panel's Leave: owners
 * and managers see those of the staff they manage, and everyone their own.
 * A leave year starts when the gym's owners chose.
 */
class LeaveController extends Controller
{
    public function __construct(private CurrentOrganization $currentOrganization, private CurrentStaff $currentStaff) {}

    /**
     * Each person's leave in the leave year ?day=YYYY-MM-DD falls in (today
     * by default): annual days `allowed`, taken and `left`, which is below
     * zero when more were given, and the days of each other kind.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('seeLeave', LeaveDay::class);
        $gym = $this->currentOrganization->get();
        $day = $this->dayIn($request);
        $people = Staff::query()
            ->atAnyOfBranches($this->currentStaff->get()->limitedToBranchIds())
            ->with(['user', 'branches'])
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id'))
            ->get()
            ->filter(fn (Staff $person): bool => Gate::allows('seeLeaveOf', [LeaveDay::class, $person]));
        $balances = LeaveBalances::of($gym, array_values($people->map(fn (Staff $person): int => $person->id)->all()), $day);

        return response()->json([
            ...self::yearOf($gym, $day),
            'data' => $people->map(fn (Staff $person): array => [
                'staff' => ['id' => $person->id, 'name' => (string) $person->user?->name, 'role' => $person->role->value],
                ...self::figures($balances[$person->id]),
            ])->values()->all(),
        ]);
    }

    /**
     * The signed-in staff member's own leave in the leave year ?day= falls in.
     */
    public function mine(Request $request): JsonResponse
    {
        Gate::authorize('viewOwn', Shift::class);
        $gym = $this->currentOrganization->get();
        $day = $this->dayIn($request);

        return response()->json([...self::yearOf($gym, $day), 'data' => self::figures(LeaveBalances::ofOne($gym, $this->currentStaff->get(), $day))]);
    }

    /**
     * Set the annual days the person has: `days_a_year`, their own number or
     * null for the gym's, and `extra_days` in the leave year `day` falls in
     * (today by default).
     */
    public function update(Request $request, Staff $staff): JsonResponse
    {
        Gate::authorize('setLeaveOf', [LeaveDay::class, $staff]);
        $request->validate([
            'days_a_year' => ['present', 'nullable', 'integer', 'between:0,'.LeaveAllowance::MOST_DAYS],
            'extra_days' => ['required', 'integer', 'between:0,'.LeaveAllowance::MOST_DAYS],
        ]);
        $gym = $this->currentOrganization->get();
        $day = $this->dayIn($request);
        [$startsOn, $endsOn] = GymRules::of($gym)->leaveYear()->around($day);
        LeaveAllowance::setFor($staff, $request->input('days_a_year') === null ? null : $request->integer('days_a_year'), $request->integer('extra_days'), $startsOn, $endsOn, $this->currentStaff->get());

        return response()->json([...self::yearOf($gym, $day), 'data' => self::figures(LeaveBalances::ofOne($gym, $staff, $day))]);
    }

    private function dayIn(Request $request): CarbonImmutable
    {
        $request->validate(['day' => ['nullable', 'date_format:Y-m-d']]);

        return $request->filled('day') ? CarbonImmutable::parse($request->string('day')->toString()) : $this->currentOrganization->get()->today();
    }

    /**
     * @return array{starts_on: string, ends_on: string}
     */
    private static function yearOf(Organization $gym, CarbonImmutable $day): array
    {
        [$startsOn, $endsOn] = GymRules::of($gym)->leaveYear()->around($day);

        return ['starts_on' => $startsOn->toDateString(), 'ends_on' => $endsOn->toDateString()];
    }

    /**
     * @return array{allowed: int, days_a_year: int|null, extra_days: int, annual: int, left: int, sick: int, unpaid: int, other: int}
     */
    private static function figures(LeaveBalance $balance): array
    {
        return [
            'allowed' => $balance->allowed(),
            'days_a_year' => $balance->ownDays,
            'extra_days' => $balance->extraDays,
            'annual' => $balance->taken(LeaveKind::Annual),
            'left' => $balance->left(),
            'sick' => $balance->taken(LeaveKind::Sick),
            'unpaid' => $balance->taken(LeaveKind::Unpaid),
            'other' => $balance->taken(LeaveKind::Other),
        ];
    }
}

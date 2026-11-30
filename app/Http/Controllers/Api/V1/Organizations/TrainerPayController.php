<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainingSession;
use App\Http\Controllers\Controller;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Trainer pay in the staff app (ADR 0052): what each trainer earned in a
 * month for the roles that see money, at their branches, and a trainer's
 * own earnings.
 */
class TrainerPayController extends Controller
{
    /**
     * Each trainer's pay a session, sessions completed and no-shows, and
     * earnings in ?month=YYYY-MM (this month by default).
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('viewAny', TrainerRate::class);

        $period = $this->period($request, $currentOrganization, $currentStaff->get()->limitedToBranchIds());
        $earnings = TrainingSession::earningsBetween($period->startsAt(), $period->endsBefore(), $period->branchIds);
        $rates = TrainerRate::query()->get()->keyBy('trainer_staff_id');
        $branchIds = $period->branchIds;

        $trainers = Staff::query()
            ->where('role', StaffRole::Trainer)
            ->when($branchIds !== null, fn ($query) => $query->where(fn ($query) => $query->where('works_at_all_branches', true)->orWhereHas('branches', fn ($branches) => $branches->whereKey($branchIds))))
            ->with('user')
            ->get()
            ->sortBy(fn (Staff $staff): string => (string) $staff->user?->name);

        return response()->json([
            'month' => $period->from->format('Y-m'),
            'data' => $trainers->values()->map(fn (Staff $trainer): array => [
                'trainer' => ['id' => $trainer->id, 'name' => (string) $trainer->user?->name],
                'rate' => self::rateOf($rates->get($trainer->id)),
                ...self::figures($earnings[$trainer->id] ?? null),
            ])->all(),
        ]);
    }

    /**
     * The signed-in trainer's sessions completed and missed, and earnings, in
     * ?month=YYYY-MM.
     */
    public function mine(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('viewOwn', TrainerRate::class);

        $period = $this->period($request, $currentOrganization, null);
        $trainer = $currentStaff->get();

        return response()->json([
            'month' => $period->from->format('Y-m'),
            'data' => [
                'rate' => self::rateOf(TrainerRate::query()->where('trainer_staff_id', $trainer->id)->first()),
                ...self::figures(TrainingSession::earningsBetween($period->startsAt(), $period->endsBefore())[$trainer->id] ?? null),
            ],
        ]);
    }

    /**
     * @param  list<int>|null  $branchIds
     */
    private function period(Request $request, CurrentOrganization $currentOrganization, ?array $branchIds): ReportPeriod
    {
        $request->validate(['month' => ['nullable', 'date_format:Y-m']]);

        $gym = $currentOrganization->get();
        $start = $request->filled('month') ? CarbonImmutable::parse($request->string('month')->toString().'-01') : $gym->today()->startOfMonth();

        return new ReportPeriod($gym, $start, $start->endOfMonth()->startOfDay(), $branchIds);
    }

    /**
     * @return array{kind: string, percent: int|null, amount: Money|null}|null
     */
    private static function rateOf(?TrainerRate $rate): ?array
    {
        return $rate === null ? null : [
            'kind' => $rate->kind->value,
            'percent' => $rate->percent,
            'amount' => $rate->amount_minor === null ? null : $rate->amount(),
        ];
    }

    /**
     * @param  array{completed: int, no_shows: int, earned: Money}|null  $earnings
     * @return array{completed: int, no_shows: int, earned: Money}
     */
    private static function figures(?array $earnings): array
    {
        return $earnings ?? ['completed' => 0, 'no_shows' => 0, 'earned' => Money::zero()];
    }
}

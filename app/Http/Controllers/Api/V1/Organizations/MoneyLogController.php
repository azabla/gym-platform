<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Resources\V1\ActivityRecordResource;
use App\Reports\MoneyLogReport;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class MoneyLogController extends Controller
{
    /**
     * The money log, newest first, 50 per page (ADR 0046, 0069): owners and
     * accountants see it all, managers their branches' and the gym-wide
     * records, though not what the whole gym spent or what staff are paid
     * (ADR 0080). Filters: ?from= and ?to= (the gym's days), ?branch_id=,
     * ?staff_id=, ?action[]= and ?flagged=0|1.
     */
    public function index(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): AnonymousResourceCollection
    {
        Gate::authorize('export', ActivityRecord::class);

        $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', Rule::when($request->filled('from'), 'after_or_equal:from')],
            'branch_id' => ['nullable', 'integer', Rule::in($currentStaff->get()->branchesWorkedAt()->modelKeys())],
            'staff_id' => ['nullable', 'integer'],
            'action' => ['nullable', 'array'],
            'action.*' => [Rule::enum(ActivityAction::class)],
            'flagged' => ['nullable', 'boolean'],
        ]);

        $timezone = $currentOrganization->get()->timezone;
        $actions = array_values(array_map(fn (mixed $action): ActivityAction => ActivityAction::from((string) $action), (array) $request->input('action', [])));

        $page = MoneyLogReport::filtered(
            ActivityRecord::query(),
            $request->filled('staff_id') ? $request->integer('staff_id') : null,
            $actions,
            $request->filled('flagged') ? $request->boolean('flagged') : null,
        )
            ->seenAtBranches($request->filled('branch_id') ? [$request->integer('branch_id')] : $currentStaff->get()->limitedToBranchIds())
            ->seenBy($currentStaff->get())
            ->when($request->filled('from'), fn ($query) => $query->where('occurred_at', '>=', CarbonImmutable::parse($request->string('from')->toString(), $timezone)->utc()))
            ->when($request->filled('to'), fn ($query) => $query->where('occurred_at', '<', CarbonImmutable::parse($request->string('to')->toString(), $timezone)->addDay()->utc()))
            ->with(['staff.user', 'branch'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(50);

        return ActivityRecordResource::collection($page);
    }
}

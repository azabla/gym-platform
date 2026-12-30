<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class BranchRulesController extends Controller
{
    /**
     * The branch's numbers (ADR 0087): those of its `own`, null where the
     * gym's counts, and those `in_force` there. Fees are amounts written as text, such as
     * "150.00".
     */
    public function show(Branch $branch): JsonResponse
    {
        Gate::authorize('view', $branch);

        return self::describe($branch);
    }

    /**
     * Give the branch the numbers sent in `rules`, null for the gym's, and
     * leave the rest. Owners only. A number about something the gym's
     * platform plan doesn't include is refused (`403 NOT_IN_PACKAGE`).
     */
    public function update(Request $request, Branch $branch, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('setRules', $branch);
        $request->validate(['rules' => ['required', 'array:'.implode(',', array_column(GymRule::perBranch(), 'value'))]]);
        $values = GymRule::read($request->array('rules'));
        $problems = BranchRules::problemsWith($values);

        if ($problems !== []) {
            throw ValidationException::withMessages(array_combine(array_map(fn (string $name): string => "rules.{$name}", array_keys($problems)), $problems));
        }

        foreach (array_keys($values) as $name) {
            GymRule::from($name)->requireItsUse();
        }

        BranchRules::of($branch)->set($values, $currentStaff->get());

        return self::describe($branch);
    }

    private static function describe(Branch $branch): JsonResponse
    {
        $names = array_column(GymRule::perBranch(), 'value');

        return response()->json(['data' => [
            'own' => GymRule::write(BranchRules::of($branch)->only($names)),
            'in_force' => GymRule::write(GymRules::at($branch->id, $branch->organization_id)->only($names)),
        ]]);
    }
}

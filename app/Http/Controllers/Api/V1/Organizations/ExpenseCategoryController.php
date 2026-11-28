<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\ExpenseCategory;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * The gym's expense categories, to choose from when recording an expense
 * (ADR 0047): the built-in ones and the gym's own, archived ones left out,
 * named in the staff member's language.
 */
class ExpenseCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', ExpenseCategory::class);

        $categories = ExpenseCategory::query()->orderBy('id')->get()
            ->map(fn (ExpenseCategory $category): array => [
                'id' => $category->id,
                'name' => $category->displayName(),
                'built_in' => $category->default_key !== null,
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json(['data' => $categories]);
    }
}

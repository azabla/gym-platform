<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * The desk shop's stock in the staff app (ADR 0073), as in the panel: each
 * product's level at the staff member's branches, receiving a delivery and
 * counting. What the stock rules refuse is a 422.
 */
class StockController extends Controller
{
    /**
     * Each product (not archived) with how many are at each of the staff
     * member's branches, or at ?branch_id= alone, and whether it is running
     * low at any of them.
     */
    public function index(Request $request, CurrentStaff $currentStaff): JsonResponse
    {
        Gate::authorize('viewAny', StockMovement::class);

        $staff = $currentStaff->get();
        $request->validate(['branch_id' => ['nullable', 'integer', Rule::in($staff->branchesWorkedAt()->modelKeys())]], ['branch_id.in' => 'Choose a branch you work at.']);

        $branches = $staff->branchesWorkedAt()->when($request->filled('branch_id'), fn ($branches) => $branches->where('id', $request->integer('branch_id')))->values();
        $branchIds = array_map(fn (Branch $branch): int => $branch->id, $branches->all());
        $levels = StockMovement::levels($branchIds);
        $low = array_flip(StockMovement::runningLow($branchIds));

        $products = Product::query()->orderBy('name')->get()
            ->map(fn (Product $product): array => [
                'product' => ['id' => $product->id, 'name' => $product->name, 'price' => $product->price, 'low_stock_at' => $product->low_stock_at],
                'branches' => $branches->map(fn (Branch $branch): array => [
                    'id' => $branch->id,
                    'name' => $branch->name,
                    'in_stock' => $levels[$product->id][$branch->id] ?? 0,
                ])->values()->all(),
                'running_low' => isset($low[$product->id]),
            ])
            ->values();

        return response()->json(['data' => $products]);
    }

    /**
     * Receive a delivery at a branch the staff member works at: lines of
     * product_id and quantity (1 to 9999), and an optional note. Responds
     * with each product's level there now.
     */
    public function deliveries(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('receive', StockMovement::class);

        $staff = $currentStaff->get();
        $request->validate([
            'branch_id' => ['required', 'integer', Rule::in($staff->branchesWorkedAt()->modelKeys())],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.product_id' => ['required', 'integer', self::aProduct($currentOrganization->get()->id)],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.StockMovement::MOST_QUANTITY],
            'note' => ['nullable', 'string', 'max:200'],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $branch = Branch::query()->findOrFail($request->integer('branch_id'));
        $products = Product::query()->withTrashed()->whereKey(array_map(fn (array $line): int => (int) $line['product_id'], (array) $request->input('lines')))->get()->keyBy('id');
        $lines = array_values(array_map(fn (array $line): array => ['product' => $products->get((int) $line['product_id']), 'quantity' => (int) $line['quantity']], (array) $request->input('lines')));

        $movements = StockMovement::receive($staff, $branch, $lines, $request->filled('note') ? $request->string('note')->toString() : null);

        return response()->json(['data' => self::levelsAfter($movements, $branch)], Response::HTTP_CREATED);
    }

    /**
     * Count a product at a branch: how many are on the shelf. The difference
     * from what was expected is recorded and in the money log, a shortfall
     * flagged. Owners and managers.
     */
    public function counts(Request $request, CurrentStaff $currentStaff, CurrentOrganization $currentOrganization): JsonResponse
    {
        Gate::authorize('count', StockMovement::class);

        $staff = $currentStaff->get();
        $request->validate([
            'branch_id' => ['required', 'integer', Rule::in($staff->branchesWorkedAt()->modelKeys())],
            'product_id' => ['required', 'integer', self::aProduct($currentOrganization->get()->id)],
            'counted' => ['required', 'integer', 'min:0', 'max:999999'],
            'note' => ['nullable', 'string', 'max:200'],
        ], ['branch_id.in' => 'Choose a branch you work at.']);

        $branch = Branch::query()->findOrFail($request->integer('branch_id'));
        $movement = StockMovement::count($staff, $branch, Product::query()->withTrashed()->findOrFail($request->integer('product_id')), $request->integer('counted'), $request->filled('note') ? $request->string('note')->toString() : null);

        return response()->json(['data' => [
            'product_id' => $movement->product_id,
            'branch_id' => $branch->id,
            'counted' => $movement->counted,
            'difference' => $movement->change,
        ]], Response::HTTP_CREATED);
    }

    private static function aProduct(int $organizationId): Exists
    {
        return Rule::exists(Product::class, 'id')->where('organization_id', $organizationId);
    }

    /**
     * @param  list<StockMovement>  $movements
     * @return list<array{product_id: int, received: int, in_stock: int}>
     */
    private static function levelsAfter(array $movements, Branch $branch): array
    {
        return array_map(fn (StockMovement $movement): array => [
            'product_id' => $movement->product_id,
            'received' => $movement->change,
            'in_stock' => StockMovement::levelOf($movement->product, $branch),
        ], $movements);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Product;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ProductController extends Controller
{
    /**
     * The gym's shop products, by name (ADR 0073), to sell or receive: the
     * price, the low-stock level and, for staff who see money, the cost
     * price. Archived products aren't listed.
     */
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Product::class);

        $seesCost = Gate::allows('export', Payment::class);
        $products = Product::query()->orderBy('name')->get()
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'price' => $product->price,
                'low_stock_at' => $product->low_stock_at,
                ...($seesCost ? ['cost' => $product->cost()] : []),
            ])
            ->values();

        return response()->json(['data' => $products]);
    }
}

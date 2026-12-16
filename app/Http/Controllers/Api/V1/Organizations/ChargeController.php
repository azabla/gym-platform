<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\Charge;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class ChargeController extends Controller
{
    /**
     * The gym's price list of charges for invoices, by name (ADR 0071), to
     * pick for an invoice line.
     */
    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', Charge::class);

        $charges = Charge::query()->orderBy('name')->get()
            ->map(fn (Charge $charge): array => ['id' => $charge->id, 'name' => $charge->name, 'price' => $charge->price])
            ->values();

        return response()->json(['data' => $charges]);
    }
}

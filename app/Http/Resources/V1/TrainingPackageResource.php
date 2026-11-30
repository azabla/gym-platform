<?php

namespace App\Http\Resources\V1;

use App\Domains\Training\Models\TrainingPackage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A training package the gym sells (ADR 0052).
 *
 * @mixin TrainingPackage
 */
class TrainingPackageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'sessions_count' => $this->sessions_count,
            'valid_days' => $this->valid_days,
            'price' => $this->price,
            'price_per_session' => $this->pricePerSession(),
            'branch_ids' => $this->limitedToBranchIds(),
        ];
    }
}

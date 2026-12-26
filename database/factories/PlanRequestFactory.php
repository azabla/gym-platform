<?php

namespace Database\Factories;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\PlatformBilling\Models\PlanRequest;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PlanRequest>
 */
class PlanRequestFactory extends Factory
{
    protected $model = PlanRequest::class;

    /**
     * Define the model's default state: an owner's request, waiting.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'platform_plan_id' => PlatformPlan::factory(),
            'asked_by_staff_id' => fn (array $attributes) => Staff::factory()->owner()->create(['organization_id' => $attributes['organization_id']])->getKey(),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Models\Branch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GroupClass>
 */
class GroupClassFactory extends Factory
{
    protected $model = GroupClass::class;

    /**
     * Define the model's default state: an hour tomorrow at 15:00 UTC, 20 places, no trainer.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'class_type_id' => ClassType::factory(),
            'organization_id' => fn (array $attributes) => ClassType::query()->acrossOrganizations()->findOrFail($attributes['class_type_id'])->organization_id,
            'branch_id' => fn (array $attributes) => Branch::factory()->state(['organization_id' => $attributes['organization_id']]),
            'starts_at' => fn () => CarbonImmutable::tomorrow()->setTime(15, 0),
            'minutes' => 60,
            'capacity' => 20,
        ];
    }
}

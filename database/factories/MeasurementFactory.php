<?php

namespace Database\Factories;

use App\Domains\Members\Models\Member;
use App\Domains\Training\Models\Measurement;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Measurement>
 */
class MeasurementFactory extends Factory
{
    /**
     * A member's weight and waist, taken today by the member.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'organization_id' => fn (array $attributes): int => Member::query()->withoutGlobalScopes()->findOrFail($attributes['member_id'])->organization_id,
            'taken_on' => now()->toDateString(),
            'weight' => fake()->randomFloat(1, 55, 110),
            'waist' => fake()->randomFloat(1, 65, 110),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPackage;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrainingPackage>
 */
class TrainingPackageFactory extends Factory
{
    protected $model = TrainingPackage::class;

    /**
     * Define the model's default state: 10 sessions in 60 days.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'sessions_count' => 10,
            'valid_days' => 60,
            'price' => Money::of((string) fake()->numberBetween(20, 80).'00'),
        ];
    }
}

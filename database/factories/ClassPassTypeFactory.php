<?php

namespace Database\Factories;

use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassPassType>
 */
class ClassPassTypeFactory extends Factory
{
    protected $model = ClassPassType::class;

    /**
     * Define the model's default state: 10 classes in 60 days, covering every class.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => ucfirst(fake()->unique()->words(2, true)),
            'classes_count' => 10,
            'valid_days' => 60,
            'price' => Money::of((string) fake()->numberBetween(5, 30).'00'),
        ];
    }

    /**
     * A one-class drop-in, valid for a day.
     */
    public function dropIn(): static
    {
        return $this->state(['name' => 'Drop-in', 'classes_count' => 1, 'valid_days' => 1, 'price' => Money::of('200')]);
    }
}

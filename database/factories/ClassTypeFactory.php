<?php

namespace Database\Factories;

use App\Domains\Classes\Models\ClassType;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassType>
 */
class ClassTypeFactory extends Factory
{
    protected $model = ClassType::class;

    /**
     * Define the model's default state: a class in every plan.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => ucfirst(fake()->unique()->word()),
            'description' => null,
        ];
    }
}

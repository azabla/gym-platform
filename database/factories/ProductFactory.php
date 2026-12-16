<?php

namespace Database\Factories;

use App\Domains\Billing\Models\Product;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Product>
 */
class ProductFactory extends Factory
{
    protected $model = Product::class;

    /**
     * Define the model's default state.
     *
     * Water at 25 ETB, costing the gym 15, running low at 5 or fewer.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => 'Water 500 ml',
            'price' => Money::of('25'),
            'cost_minor' => 1500,
            'low_stock_at' => 5,
        ];
    }
}

<?php

namespace Database\Factories;

use App\Domains\Billing\Models\ShopSale;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShopSale>
 */
class ShopSaleFactory extends Factory
{
    protected $model = ShopSale::class;

    /**
     * Define the model's default state.
     *
     * A walk-in's sale of 50 ETB today, with no lines, stock or payment;
     * tests that need those sell through ShopSale::sell().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'number' => fake()->unique()->numberBetween(1, 1_000_000),
            'branch_id' => fn (array $attributes) => Branch::factory()->state(['organization_id' => $attributes['organization_id']]),
            'member_id' => null,
            'sold_by_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id']]),
            'sold_on' => now()->toDateString(),
            'total' => Money::of('50'),
        ];
    }
}

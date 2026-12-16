<?php

namespace Database\Factories;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    protected $model = Invoice::class;

    /**
     * Define the model's default state.
     *
     * An invoice of 300 ETB raised today at a branch of its gym, with no
     * lines; tests that need lines raise one with Invoice::raise().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'number' => fn (): int => fake()->unique()->numberBetween(1000, 999999),
            'member_id' => fn (array $attributes) => Member::factory()->state(['organization_id' => $attributes['organization_id']]),
            'branch_id' => fn (array $attributes) => Branch::factory()->state(['organization_id' => $attributes['organization_id']]),
            'issued_by_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id']]),
            'issued_on' => now()->toDateString(),
            'total' => Money::of('300'),
        ];
    }
}

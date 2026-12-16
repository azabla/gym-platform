<?php

namespace Database\Factories;

use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepeatingInvoice>
 */
class RepeatingInvoiceFactory extends Factory
{
    protected $model = RepeatingInvoice::class;

    /**
     * Define the model's default state.
     *
     * A locker for a month, 300 ETB, raised on the 1st of each month from
     * today and due a week later; tests that need it to run start one with
     * RepeatingInvoice::start().
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'member_id' => fn (array $attributes) => Member::factory()->state(['organization_id' => $attributes['organization_id']]),
            'branch_id' => fn (array $attributes) => Branch::factory()->state(['organization_id' => $attributes['organization_id']]),
            'created_by_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id']]),
            'lines' => [['description' => 'Locker for a month', 'quantity' => 1, 'unit_price_minor' => 30000, 'charge_id' => null]],
            'total' => Money::of('300'),
            'due_after_days' => RepeatingInvoice::DUE_AFTER_DAYS,
            'frequency' => 'monthly',
            'day' => 1,
            'time' => RepeatingInvoice::RAISED_AT,
            'starts_on' => now()->toDateString(),
        ];
    }
}

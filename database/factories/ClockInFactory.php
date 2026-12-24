<?php

namespace Database\Factories;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\ClockIn;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClockIn>
 */
class ClockInFactory extends Factory
{
    protected $model = ClockIn::class;

    /**
     * Define the model's default state: yesterday from 05:00 to 13:00 UTC,
     * clocked in and out by themselves.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'organization_id' => fn (array $attributes) => Staff::query()->acrossOrganizations()->findOrFail($attributes['staff_id'])->organization_id,
            'branch_id' => fn (array $attributes) => Branch::factory()->state(['organization_id' => $attributes['organization_id']]),
            'clocked_in_at' => fn () => CarbonImmutable::yesterday()->setTime(5, 0),
            'clocked_out_at' => fn (array $attributes) => CarbonImmutable::parse($attributes['clocked_in_at'])->addHours(8),
        ];
    }
}

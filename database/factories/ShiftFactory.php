<?php

namespace Database\Factories;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shifts\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Shift>
 */
class ShiftFactory extends Factory
{
    protected $model = Shift::class;

    /**
     * Define the model's default state: tomorrow from 05:00 to 13:00 UTC, as
     * the week gave it.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'organization_id' => fn (array $attributes) => Staff::query()->acrossOrganizations()->findOrFail($attributes['staff_id'])->organization_id,
            'branch_id' => fn (array $attributes) => Branch::factory()->state(['organization_id' => $attributes['organization_id']]),
            'starts_at' => fn () => CarbonImmutable::tomorrow()->setTime(5, 0),
            'ends_at' => fn (array $attributes) => CarbonImmutable::parse($attributes['starts_at'])->addHours(8),
            'day' => fn (array $attributes) => CarbonImmutable::parse($attributes['starts_at'])->toDateString(),
        ];
    }
}

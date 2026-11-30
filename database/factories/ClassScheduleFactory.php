<?php

namespace Database\Factories;

use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassSchedule>
 */
class ClassScheduleFactory extends Factory
{
    protected $model = ClassSchedule::class;

    /**
     * Define the model's default state: an hour on Mondays at 18:00, 20 places, from today.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'class_type_id' => ClassType::factory(),
            'organization_id' => fn (array $attributes) => ClassType::query()->acrossOrganizations()->findOrFail($attributes['class_type_id'])->organization_id,
            'branch_id' => fn (array $attributes) => Branch::factory()->state(['organization_id' => $attributes['organization_id']]),
            'weekday' => 1,
            'starts_at' => '18:00:00',
            'minutes' => 60,
            'capacity' => 20,
            'starts_on' => fn () => CarbonImmutable::today(),
            'created_by_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id']]),
        ];
    }
}

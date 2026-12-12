<?php

namespace Database\Factories;

use App\Domains\Members\Models\Audience;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Audience>
 */
class AudienceFactory extends Factory
{
    protected $model = Audience::class;

    /**
     * Define the model's default state.
     *
     * Members to win back, saved by a staff member of its gym.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'created_by_staff_id' => fn (array $attributes) => Staff::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
            'name' => 'To win back',
            'rules' => ['to_win_back' => true],
        ];
    }
}

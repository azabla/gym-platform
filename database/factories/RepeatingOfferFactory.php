<?php

namespace Database\Factories;

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepeatingOffer>
 */
class RepeatingOfferFactory extends Factory
{
    protected $model = RepeatingOffer::class;

    /**
     * Define the model's default state.
     *
     * 25% off on the 1st of each month at 09:00 to an audience of its gym,
     * each run's codes lasting 14 days, running from today.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'created_by_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id']]),
            'audience_id' => fn (array $attributes) => Audience::factory()->state([
                'organization_id' => $attributes['organization_id'],
                'created_by_staff_id' => $attributes['created_by_staff_id'],
            ]),
            'offer' => 'Come back',
            'discount' => '25%',
            'valid_days' => RepeatingOffer::VALID_DAYS,
            'frequency' => 'monthly',
            'day' => 1,
            'time' => '09:00',
            'starts_on' => CarbonImmutable::now()->toDateString(),
            'next_run_at' => null,
        ];
    }
}

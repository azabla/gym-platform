<?php

namespace Database\Factories;

use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ScheduledOffer>
 */
class ScheduledOfferFactory extends Factory
{
    protected $model = ScheduledOffer::class;

    /**
     * Define the model's default state.
     *
     * 20% off everything, going out tomorrow and lasting 30 days after,
     * scheduled by a staff member of its gym, with no members yet.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'scheduled_by_staff_id' => fn (array $attributes) => Staff::factory()->state([
                'organization_id' => $attributes['organization_id'],
            ]),
            'offer' => 'Win back',
            'discount' => '20%',
            'ends_on' => CarbonImmutable::now()->addDays(31)->toDateString(),
            'send_at' => CarbonImmutable::now()->addDay(),
        ];
    }

    /**
     * Given already, to this many members.
     */
    public function given(int $count = 1): static
    {
        return $this->state(fn (): array => [
            'send_at' => CarbonImmutable::now()->subHour(),
            'sent_at' => CarbonImmutable::now()->subHour(),
            'given_count' => $count,
            'skipped_count' => 0,
        ]);
    }

    public function cancelled(): static
    {
        return $this->state(fn (): array => ['cancelled_at' => CarbonImmutable::now()]);
    }
}

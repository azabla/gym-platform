<?php

namespace Database\Factories;

use App\Domains\Memberships\Enums\LeadSource;
use App\Domains\Memberships\Enums\LeadStatus;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Organizations\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Lead>
 */
class LeadFactory extends Factory
{
    /**
     * A new lead who called the gym, with no branch and nobody following up.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'full_name' => fake()->name(),
            'phone' => '+2519'.fake()->unique()->numerify('########'),
            'source' => LeadSource::PhoneCall,
            'status' => LeadStatus::New,
            'last_activity_at' => now(),
        ];
    }
}

<?php

namespace Database\Factories;

use App\Domains\Billing\Models\Charge;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Charge>
 */
class ChargeFactory extends Factory
{
    protected $model = Charge::class;

    /**
     * Define the model's default state.
     *
     * A locker for a month at 300 ETB.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'name' => 'Locker for a month',
            'price' => Money::of('300'),
        ];
    }
}

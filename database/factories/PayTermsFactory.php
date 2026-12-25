<?php

namespace Database\Factories;

use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Models\PayTerms;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayTerms>
 */
class PayTermsFactory extends Factory
{
    protected $model = PayTerms::class;

    /**
     * Define the model's default state: 10,000 birr a month from the start
     * of this year, with no tax or pension taken.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'staff_id' => Staff::factory(),
            'organization_id' => fn (array $attributes) => Staff::query()->acrossOrganizations()->findOrFail($attributes['staff_id'])->organization_id,
            'starts_on' => fn () => CarbonImmutable::today()->startOfYear(),
            'month' => fn (array $attributes) => CarbonImmutable::parse($attributes['starts_on'])->startOfMonth(),
            'basis' => PayBasis::Monthly,
            'amount_minor' => 1_000_000,
            'currency' => 'ETB',
            'takes_tax' => false,
            'takes_pension' => false,
            'set_by_staff_id' => fn (array $attributes) => Staff::factory()->owner()->state(['organization_id' => $attributes['organization_id']]),
        ];
    }

    /**
     * Paid by the hour, 100 birr unless another amount is given.
     */
    public function hourly(int $minor = 10_000): static
    {
        return $this->state(['basis' => PayBasis::Hourly, 'amount_minor' => $minor]);
    }

    /**
     * Paid for their sessions only.
     */
    public function sessionsOnly(): static
    {
        return $this->state(['basis' => PayBasis::Sessions, 'amount_minor' => null, 'currency' => null]);
    }
}

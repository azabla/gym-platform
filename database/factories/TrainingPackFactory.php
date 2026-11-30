<?php

namespace Database\Factories;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrainingPack>
 */
class TrainingPackFactory extends Factory
{
    protected $model = TrainingPack::class;

    /**
     * Define the model's default state: 10 sessions over 60 days from today,
     * for a member of the gym, trained at their home branch.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'organization_id' => fn (array $attributes) => $this->memberOf($attributes)->organization_id,
            'branch_id' => fn (array $attributes) => $this->memberOf($attributes)->home_branch_id,
            'training_package_id' => fn (array $attributes) => TrainingPackage::factory()->state(['organization_id' => $attributes['organization_id']]),
            'trainer_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id'], 'role' => StaffRole::Trainer]),
            'sold_by_staff_id' => fn (array $attributes) => $attributes['trainer_staff_id'],
            'sessions_count' => 10,
            'price' => Money::of('6000'),
            'starts_on' => fn () => CarbonImmutable::today(),
            'ends_on' => fn (array $attributes) => CarbonImmutable::parse($attributes['starts_on'])->addDays(59),
        ];
    }

    /**
     * Trained by the trainer.
     */
    public function trainedBy(Staff $trainer): static
    {
        return $this->state(['trainer_staff_id' => $trainer->id]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function memberOf(array $attributes): Member
    {
        return Member::query()->acrossOrganizations()->findOrFail($attributes['member_id']);
    }
}

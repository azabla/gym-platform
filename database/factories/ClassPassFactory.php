<?php

namespace Database\Factories;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ClassPass>
 */
class ClassPassFactory extends Factory
{
    protected $model = ClassPass::class;

    /**
     * Define the model's default state: 10 classes over 60 days from today,
     * for a member of the gym, sold at their home branch.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'member_id' => Member::factory(),
            'organization_id' => fn (array $attributes) => $this->memberOf($attributes)->organization_id,
            'branch_id' => fn (array $attributes) => $this->memberOf($attributes)->home_branch_id,
            'class_pass_type_id' => fn (array $attributes) => ClassPassType::factory()->state(['organization_id' => $attributes['organization_id']]),
            'sold_by_staff_id' => fn (array $attributes) => Staff::factory()->state(['organization_id' => $attributes['organization_id']]),
            'classes_count' => 10,
            'price' => Money::of('1500'),
            'starts_on' => fn () => CarbonImmutable::today(),
            'ends_on' => fn (array $attributes) => CarbonImmutable::parse($attributes['starts_on'])->addDays(59),
        ];
    }

    /**
     * Of the pass type, with its classes.
     */
    public function ofType(ClassPassType $passType): static
    {
        return $this->state(['class_pass_type_id' => $passType->id, 'classes_count' => $passType->classes_count, 'price' => $passType->price]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function memberOf(array $attributes): Member
    {
        return Member::query()->acrossOrganizations()->findOrFail($attributes['member_id']);
    }
}

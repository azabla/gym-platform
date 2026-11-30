<?php

namespace Database\Factories;

use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<TrainingSession>
 */
class TrainingSessionFactory extends Factory
{
    protected $model = TrainingSession::class;

    /**
     * Define the model's default state: an hour booked tomorrow at 07:00 UTC,
     * with the pack's member and trainer.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'training_pack_id' => TrainingPack::factory(),
            'organization_id' => fn (array $attributes) => $this->packOf($attributes)->organization_id,
            'member_id' => fn (array $attributes) => $this->packOf($attributes)->member_id,
            'trainer_staff_id' => fn (array $attributes) => $this->packOf($attributes)->trainer_staff_id,
            'starts_at' => fn () => CarbonImmutable::tomorrow()->setTime(7, 0),
            'minutes' => 60,
            'status' => TrainingSessionStatus::Booked,
        ];
    }

    /**
     * In the given status.
     */
    public function status(TrainingSessionStatus $status): static
    {
        return $this->state(['status' => $status]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function packOf(array $attributes): TrainingPack
    {
        return TrainingPack::query()->acrossOrganizations()->findOrFail($attributes['training_pack_id']);
    }
}

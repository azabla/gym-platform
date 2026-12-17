<?php

namespace App\Http\Resources\V1;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A member's goal for one measure (ADR 0074), for both apps: from its start
 * to the target, by an optional day, where it stands (active, reached,
 * missed or stopped), how far there the latest value is (0 to 1), and who
 * set it (null when the member did).
 *
 * @mixin ProgressGoal
 */
class ProgressGoalResource extends JsonResource
{
    /**
     * The latest value of each measure, by member, for how far there.
     *
     * @var array<int, array<string, array{value: float, taken_on: CarbonImmutable}>>
     */
    private static array $latest = [];

    /**
     * Load everything the response shows, once for all the goals.
     */
    public static function loadDetails(ProgressGoal ...$goals): void
    {
        $goals = new Collection($goals);
        $goals->load(['setBy.user', 'member']);

        foreach ($goals->pluck('member')->filter()->unique('id') as $member) {
            self::$latest[$member->id] = Measurement::latestOf($member);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $now = self::$latest[$this->member_id][$this->measure->value]['value'] ?? null;

        return [
            'id' => $this->id,
            'member_id' => $this->member_id,
            'measure' => $this->measure->value,
            'unit' => $this->measure->unit(),
            'start_value' => $this->start_value,
            'target' => $this->target,
            'latest_value' => $now,
            'progress' => $this->reached_at !== null ? 1.0 : ($now === null ? 0.0 : $this->progressAt($now)),
            'by_on' => $this->by_on?->toDateString(),
            'status' => $this->statusOn(Organization::query()->findOrFail($this->organization_id)->today())->value,
            'set_by' => $this->set_by_staff_id === null ? null : ['id' => $this->set_by_staff_id, 'name' => (string) $this->setBy?->user?->name],
            'set_at' => $this->created_at?->toIso8601String(),
            'reached_at' => $this->reached_at?->toIso8601String(),
            'stopped_at' => $this->stopped_at?->toIso8601String(),
        ];
    }
}

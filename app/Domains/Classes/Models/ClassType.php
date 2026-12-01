<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Domains\Classes\Policies\ClassTypePolicy;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Database\Factories\ClassTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * A group class a gym runs, such as Boxing or Yoga (ADR 0055). Members take
 * it through their plan: it is in every plan, or only in chosen ones.
 * Archiving it (a soft delete) stops new classes of it.
 */
#[Fillable(['name', 'description'])]
#[UseFactory(ClassTypeFactory::class)]
#[UsePolicy(ClassTypePolicy::class)]
class ClassType extends Model
{
    /** @use HasFactory<ClassTypeFactory> */
    use BelongsToOrganization, HasFactory, SoftDeletes;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'in_every_plan' => true,
    ];

    /**
     * The plans it is in, when it isn't in every plan.
     *
     * @return BelongsToMany<Plan, $this>
     */
    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class)->withTrashed();
    }

    /**
     * Put the class in every plan.
     */
    public function includeInEveryPlan(): void
    {
        DB::transaction(function (): void {
            $this->plans()->detach();
            $this->forceFill(['in_every_plan' => true])->save();
        });
    }

    /**
     * Put the class only in the plans.
     */
    public function includeOnlyIn(Plan ...$plans): void
    {
        DB::transaction(function () use ($plans): void {
            $this->forceFill(['in_every_plan' => false])->save();
            $this->plans()->syncWithPivotValues(
                array_map(fn (Plan $plan): int => $plan->getKey(), $plans),
                ['organization_id' => $this->organization_id],
            );
        });
    }

    /**
     * Whether a membership of the plan lets the member take the class.
     */
    public function isInPlan(int $planId): bool
    {
        return $this->in_every_plan || $this->plans()->whereKey($planId)->exists();
    }

    /**
     * The gym's class type that already has the name, ignoring capitals, if any.
     */
    public static function nameTakenBy(string $name, ?self $ignoring = null): ?self
    {
        return static::query()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($ignoring !== null, fn (Builder $query) => $query->whereKeyNot($ignoring?->getKey()))
            ->first();
    }

    /**
     * Set which classes the plan includes, from the plan's side: every class
     * type in every plan stays so; the others are in the plan only when chosen.
     *
     * @param  list<int>  $classTypeIds  the class types, not in every plan, the plan should include
     */
    public static function includeInPlan(Plan $plan, array $classTypeIds): void
    {
        DB::transaction(function () use ($plan, $classTypeIds): void {
            foreach (static::query()->where('in_every_plan', false)->get() as $classType) {
                in_array($classType->id, $classTypeIds, true)
                    ? $classType->plans()->syncWithoutDetaching([$plan->getKey() => ['organization_id' => $classType->organization_id]])
                    : $classType->plans()->detach($plan->getKey());
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'in_every_plan' => 'boolean',
        ];
    }
}

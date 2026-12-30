<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Rules\RulesInForce;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The numbers one branch has instead of the gym's (ADR 0087), each null
 * where the gym's counts. Only those of GymRule::perBranch() may differ. What
 * is in force at a branch is asked of GymRules::at(), never of this.
 *
 * @property int $organization_id
 * @property int $branch_id
 * @property int|null $class_cancel_hours
 * @property int|null $session_cancel_hours
 * @property int|null $check_in_again_minutes
 * @property int|null $inside_minutes
 * @property int|null $class_late_cancel_fee in minor units
 * @property int|null $class_no_show_fee in minor units
 * @property int|null $session_late_cancel_fee in minor units
 * @property int|null $session_no_show_fee in minor units
 */
class BranchRules extends Model
{
    use BelongsToOrganization;

    protected $table = 'branch_rules';

    protected static function booted(): void
    {
        self::saved(fn () => app(RulesInForce::class)->forget());
    }

    /**
     * The branch's own numbers, all null when it never had any.
     */
    public static function of(Branch $branch): self
    {
        return self::query()->where('branch_id', $branch->id)->first()
            ?? (new self)->forceFill(['organization_id' => $branch->organization_id, 'branch_id' => $branch->id]);
    }

    /**
     * Why the numbers given can't be set, by their GymRule value, or none
     * when they can. Null, the gym's own, always can.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public static function problemsWith(array $values): array
    {
        $problems = [];

        foreach ($values as $name => $value) {
            $rule = GymRule::from($name);
            $problem = match (true) {
                ! in_array($rule, GymRule::perBranch(), true) => __('This is the same for the whole gym.'),
                $value === null => null,
                default => $rule->problemWith($value),
            };

            if ($problem !== null) {
                $problems[$name] = $problem;
            }
        }

        return $problems;
    }

    /**
     * Give the branch these numbers, null for the gym's, and log each one
     * that is different with what it was.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvalidArgumentException when one may not be set to its value
     */
    public function set(array $values, Staff $by): void
    {
        $problems = self::problemsWith($values);

        if ($problems !== []) {
            throw new InvalidArgumentException(array_key_first($problems).': '.array_first($problems));
        }

        $changes = [];

        foreach ($values as $name => $value) {
            if ($this->getAttribute($name) !== $value) {
                $changes[$name] = $value;
                $changes["{$name}_was"] = $this->getAttribute($name);
            }
        }

        if ($changes === []) {
            return;
        }

        DB::transaction(function () use ($values, $changes, $by): void {
            $this->forceFill($values)->save();

            Activity::record(ActivityAction::BranchRulesSet, $this, $by, $this->branch_id, [
                'branch' => Branch::query()->findOrFail($this->branch_id)->name,
                ...$changes,
            ]);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return array_fill_keys(array_column(GymRule::perBranch(), 'value'), 'integer');
    }
}

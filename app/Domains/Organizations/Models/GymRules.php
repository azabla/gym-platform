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
 * The numbers a gym's owners set for the whole gym (ADR 0082): how late
 * members may cancel, when they are reminded, and what the door does. Every
 * gym starts with the ones here. What each may be is in GymRule.
 *
 * @property int $organization_id
 * @property int $class_cancel_hours
 * @property int $session_cancel_hours
 * @property int|null $class_reminder_hours
 * @property int|null $session_reminder_hours
 * @property int $check_in_again_minutes
 * @property int $inside_minutes
 */
class GymRules extends Model
{
    use BelongsToOrganization;

    /**
     * When someone booked later than the gym's reminder goes out, they are
     * reminded this long before instead.
     */
    public const REMIND_LATE_BOOKERS_HOURS = 2;

    protected $table = 'gym_rules';

    /**
     * What every gym starts with.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'class_cancel_hours' => 2,
        'session_cancel_hours' => 12,
        'class_reminder_hours' => 2,
        'session_reminder_hours' => 2,
        'check_in_again_minutes' => 5,
        'inside_minutes' => 90,
    ];

    protected static function booted(): void
    {
        self::saved(fn () => app(RulesInForce::class)->forget());
    }

    /**
     * The gym's rules, the ones every gym starts with when its owners never
     * set any.
     */
    public static function of(Organization|int $gym): self
    {
        return app(RulesInForce::class)->of($gym instanceof Organization ? $gym->id : $gym);
    }

    /**
     * Change the rules given, by their GymRule value, and log each one that
     * is different with what it was.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvalidArgumentException when one may not be set to its value
     */
    public function set(array $values, ?Staff $by): void
    {
        $changes = [];

        foreach ($values as $name => $value) {
            $rule = GymRule::from($name);
            $problem = $rule->problemWith($value);

            if ($problem !== null) {
                throw new InvalidArgumentException("{$name}: {$problem}");
            }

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

            Activity::record(ActivityAction::GymRulesSet, $this, $by, null, $changes);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'class_cancel_hours' => 'integer',
            'session_cancel_hours' => 'integer',
            'class_reminder_hours' => 'integer',
            'session_reminder_hours' => 'integer',
            'check_in_again_minutes' => 'integer',
            'inside_minutes' => 'integer',
        ];
    }
}

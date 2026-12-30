<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Rules\LeaveYear;
use App\Domains\Organizations\Rules\RulesInForce;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * The numbers a gym's owners set for the whole gym (ADR 0082): how late
 * members may cancel, when they are reminded, how long codes last, and what
 * the door does. Every gym starts with the ones here. What each may be is in GymRule.
 *
 * @property int $organization_id
 * @property int $class_cancel_hours
 * @property int $session_cancel_hours
 * @property int|null $class_reminder_hours
 * @property int|null $session_reminder_hours
 * @property list<int> $membership_reminder_days
 * @property int|null $membership_sms_day
 * @property bool $membership_ended_message
 * @property list<int> $pack_reminder_days
 * @property int|null $pack_sms_day
 * @property list<int> $due_reminder_days
 * @property int $reminders_from_hour
 * @property int $promo_code_days
 * @property int $welcome_code_days
 * @property int $reward_code_days
 * @property int $check_in_again_minutes
 * @property int $inside_minutes
 * @property int $annual_leave_days
 * @property string $leave_year_starts a LeaveYear value
 * @property int $class_late_cancel_fee in minor units
 * @property int $class_no_show_fee in minor units
 * @property int $session_late_cancel_fee in minor units
 * @property int $session_no_show_fee in minor units
 */
class GymRules extends Model
{
    use BelongsToOrganization;

    /**
     * When someone booked later than the gym's reminder goes out, they are
     * reminded this long before instead.
     */
    public const REMIND_LATE_BOOKERS_HOURS = 2;

    /**
     * The day a reminder also goes by SMS, and the reminder's days.
     */
    private const SMS_OF = ['membership_sms_day' => 'membership_reminder_days', 'pack_sms_day' => 'pack_reminder_days'];

    protected $table = 'gym_rules';

    private bool $areOfABranch = false;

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
        'membership_reminder_days' => '[5, 3, 1]',
        'membership_sms_day' => 3,
        'membership_ended_message' => true,
        'pack_reminder_days' => '[3, 1]',
        'pack_sms_day' => null,
        'due_reminder_days' => '[3, 0, -3]',
        'reminders_from_hour' => 9,
        'promo_code_days' => 30,
        'welcome_code_days' => 30,
        'reward_code_days' => 90,
        'check_in_again_minutes' => 5,
        'inside_minutes' => 90,
        'annual_leave_days' => 16,
        'leave_year_starts' => LeaveYear::January->value,
        'class_late_cancel_fee' => 0,
        'class_no_show_fee' => 0,
        'session_late_cancel_fee' => 0,
        'session_no_show_fee' => 0,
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
     * The rules in force at the branch (ADR 0087): its own numbers, and the
     * gym's for the rest. To read only; a branch's are set in BranchRules.
     */
    public static function at(int $branchId, Organization|int $gym): self
    {
        return app(RulesInForce::class)->atBranches($gym instanceof Organization ? $gym->id : $gym)[$branchId] ?? self::of($gym);
    }

    /**
     * These rules with a branch's own numbers in their place.
     */
    public function withThoseOf(BranchRules $own): self
    {
        $rules = clone $this;
        $rules->areOfABranch = true;

        return $rules->forceFill(array_filter($own->only(array_column(GymRule::perBranch(), 'value')), fn (mixed $value): bool => $value !== null));
    }

    /**
     * A fee for cancelling late or not coming (ADR 0087): nothing while the
     * gym doesn't use invoices, which it is charged with.
     */
    public function fee(GymRule $rule): Money
    {
        return app(Packages::class)->includes(Feature::Invoices) ? Money::ofMinor((int) $this->getAttribute($rule->value)) : Money::zero();
    }

    /**
     * When the gym counts annual leave afresh (ADR 0085).
     */
    public function leaveYear(): LeaveYear
    {
        return LeaveYear::from($this->leave_year_starts);
    }

    /**
     * Whether the gym's reminders of the day go out by now (09:00 at first).
     */
    public static function remindersHaveStarted(Organization $gym): bool
    {
        return CarbonImmutable::now($gym->timezone)->hour >= self::of($gym)->reminders_from_hour;
    }

    /**
     * Why the rules given can't be set, by their GymRule value, or none when
     * they can: each on its own, and the SMS on one of the reminder days.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    public function problemsWith(array $values): array
    {
        $problems = [];

        foreach ($values as $name => $value) {
            $problem = GymRule::from($name)->problemWith($value);

            if ($problem !== null) {
                $problems[$name] = $problem;
            }
        }

        foreach (self::SMS_OF as $sms => $reminders) {
            if ($problems !== [] || ! array_key_exists($sms, $values) && ! array_key_exists($reminders, $values)) {
                continue;
            }

            $values += [$sms => $this->getAttribute($sms), $reminders => $this->getAttribute($reminders)];

            if ($values[$sms] !== null && $values[$reminders] !== [] && ! in_array($values[$sms], $values[$reminders], true)) {
                $problems[$sms] = __('Send the SMS with one of the reminders: choose one of their days, or no SMS.');
            }
        }

        return $problems;
    }

    /**
     * Change the rules given, by their GymRule value, and log each one that
     * is different with what it was. Reminders turned off take their SMS
     * with them.
     *
     * @param  array<string, mixed>  $values
     *
     * @throws InvalidArgumentException when one may not be set to its value
     */
    public function set(array $values, ?Staff $by): void
    {
        if ($this->areOfABranch) {
            throw new LogicException('Set a branch\'s numbers with BranchRules::set().');
        }

        $problems = $this->problemsWith($values);

        if ($problems !== []) {
            throw new InvalidArgumentException(array_key_first($problems).': '.array_first($problems));
        }

        foreach (self::SMS_OF as $sms => $reminders) {
            if (($values[$reminders] ?? null) === []) {
                $values[$sms] = null;
            }
        }

        $changes = [];
        $logged = fn (mixed $value): mixed => is_array($value) ? implode(', ', $value) : $value;

        foreach ($values as $name => $value) {
            $values[$name] = GymRule::from($name)->tidy($value);

            if ($this->getAttribute($name) !== $values[$name]) {
                $changes[$name] = $logged($values[$name]);
                $changes["{$name}_was"] = $logged($this->getAttribute($name));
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
            'membership_reminder_days' => 'array',
            'membership_sms_day' => 'integer',
            'membership_ended_message' => 'boolean',
            'pack_reminder_days' => 'array',
            'pack_sms_day' => 'integer',
            'due_reminder_days' => 'array',
            'reminders_from_hour' => 'integer',
            'promo_code_days' => 'integer',
            'welcome_code_days' => 'integer',
            'reward_code_days' => 'integer',
            'check_in_again_minutes' => 'integer',
            'inside_minutes' => 'integer',
            'annual_leave_days' => 'integer',
            'class_late_cancel_fee' => 'integer',
            'class_no_show_fee' => 'integer',
            'session_late_cancel_fee' => 'integer',
            'session_no_show_fee' => 'integer',
        ];
    }
}

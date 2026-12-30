<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Rules\ValidMoneyAmount;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Gate;

/**
 * Lets owners change some of the gym's numbers (ADR 0082), in a form made
 * from what each GymRule allows. Those about features the gym doesn't have
 * are left out.
 */
class GymRulesAction extends Action
{
    /**
     * @param  list<GymRule>  $rules
     */
    public static function for(string $name, array $rules): static
    {
        $rules = array_values(array_filter($rules, fn (GymRule $rule): bool => $rule->isOfUse()));

        return static::make($name)
            ->label(__('Change'))
            ->color('gray')
            ->modalWidth(Width::Large)
            ->visible(fn (): bool => $rules !== [] && Gate::allows('update', app(CurrentOrganization::class)->get()))
            ->fillForm(fn (): array => GymRule::write(self::rules()->only(array_map(fn (GymRule $rule): string => $rule->value, $rules))))
            ->schema(array_map(self::field(...), $rules))
            ->action(function (array $data) use ($rules): void {
                Gate::authorize('update', app(CurrentOrganization::class)->get());

                $values = [];

                foreach ($rules as $rule) {
                    $values[$rule->value] = self::read($rule, $data[$rule->value] ?? null);
                }

                self::rules()->set($values, app(CurrentStaff::class)->get());

                Notification::make()->success()->title(__('Saved.'))->send();
            });
    }

    private static function field(GymRule $rule): Component
    {
        $label = __($rule->label());

        return match (true) {
            $rule->choices() !== [] => Select::make($rule->value)->label($label)
                ->required()
                ->native(false)
                ->options($rule->choices()),
            $rule->isOnOrOff() => Toggle::make($rule->value)->label($label),
            $rule->isDays() => Select::make($rule->value)->label($label)
                ->multiple()
                ->options(self::daysOf($rule))
                ->maxItems(GymRule::MOST_DAYS)
                ->placeholder(__('Off'))
                ->live()
                ->helperText(__('Up to :count days. Leave it empty to turn them off.', ['count' => GymRule::MOST_DAYS])),
            $rule === GymRule::MembershipSmsDay => self::smsDay($rule, GymRule::MembershipReminderDays, $label),
            $rule === GymRule::PackSmsDay => self::smsDay($rule, GymRule::PackReminderDays, $label),
            $rule === GymRule::RemindersFromHour => Select::make($rule->value)->label($label)
                ->required()
                ->native(false)
                ->options(array_combine(range($rule->least(), $rule->most()), array_map($rule->inWords(...), range($rule->least(), $rule->most())))),
            default => self::number($rule)
                ->required(! $rule->canBeOff())
                ->placeholder($rule->canBeOff() ? __('Off') : null)
                ->when($rule->canBeOff(), fn (TextInput $input): TextInput => $input
                    ->helperText(__('From :least to :most. Leave it empty to turn it off.', ['least' => $rule->least(), 'most' => $rule->most()]))),
        };
    }

    /**
     * The field of one number, or of an amount, with what it may be.
     */
    public static function number(GymRule $rule): TextInput
    {
        $input = TextInput::make($rule->value)->label(__($rule->label()));

        if ($rule->isMoney()) {
            return $input
                ->prefix('ETB')
                ->helperText(__('0 for no fee, and at most :most.', ['most' => Money::ofMinor($rule->most())->format()]))
                ->rules([new ValidMoneyAmount, fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($rule): void {
                    $problem = $rule->problemWith(GymRule::read([$rule->value => $value])[$rule->value]);

                    if ($problem !== null) {
                        $fail($problem);
                    }
                }]);
        }

        return $input
            ->integer()
            ->minValue($rule->least())
            ->maxValue($rule->most())
            ->suffix(self::unitOf($rule))
            ->helperText(__('From :least to :most.', ['least' => $rule->least(), 'most' => $rule->most()]));
    }

    /**
     * One of the days chosen for the reminders, or no SMS.
     */
    private static function smsDay(GymRule $rule, GymRule $reminders, string $label): Select
    {
        return Select::make($rule->value)->label($label)
            ->native(false)
            ->options(fn (Get $get): array => array_intersect_key(self::daysOf($reminders), array_flip(array_map(intval(...), (array) $get($reminders->value)))))
            ->visible(fn (Get $get): bool => (array) $get($reminders->value) !== [])
            ->placeholder(__('No SMS'))
            ->validationMessages(['in' => __('Send the SMS with one of the reminders: choose one of their days, or no SMS.')]);
    }

    /**
     * Every day the rule allows, the first to be sent first.
     *
     * @return array<int, string>
     */
    private static function daysOf(GymRule $rule): array
    {
        $days = range($rule->most(), $rule->least(), -1);

        return array_combine($days, array_map(GymRule::dayInWords(...), $days));
    }

    private static function unitOf(GymRule $rule): string
    {
        return match ($rule) {
            GymRule::PromoCodeDays, GymRule::WelcomeCodeDays, GymRule::RewardCodeDays, GymRule::AnnualLeaveDays => __('days'),
            GymRule::CheckInAgainMinutes, GymRule::InsideMinutes => __('minutes'),
            default => __('hours before'),
        };
    }

    public static function read(GymRule $rule, mixed $value): mixed
    {
        return match (true) {
            $rule->choices() !== [] => $value,
            $rule->isOnOrOff() => (bool) $value,
            $rule->isDays() => array_map(intval(...), array_values((array) $value)),
            $rule->isMoney() => GymRule::read([$rule->value => $value])[$rule->value],
            default => $value === null || $value === '' ? null : (int) $value,
        };
    }

    private static function rules(): GymRules
    {
        return GymRules::of(app(CurrentOrganization::class)->get());
    }
}

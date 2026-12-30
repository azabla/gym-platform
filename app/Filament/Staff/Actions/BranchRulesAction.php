<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Lets owners give a branch numbers of its own instead of the gym's (ADR
 * 0087), each left empty for the gym's.
 */
class BranchRulesAction extends Action
{
    public static function getDefaultName(): ?string
    {
        return 'changeBranchRules';
    }

    /**
     * The numbers a branch may have of its own that this gym uses.
     *
     * @return list<GymRule>
     */
    public static function rules(): array
    {
        return array_values(array_filter(GymRule::perBranch(), fn (GymRule $rule): bool => $rule->isOfUse()));
    }

    /**
     * "Same as the gym: 2 hours before".
     */
    public static function sameAsTheGym(GymRule $rule, Branch $branch): string
    {
        return __('Same as the gym: :value', ['value' => $rule->inWords(GymRules::of($branch->organization_id)->getAttribute($rule->value))]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Change'))
            ->color('gray')
            ->modalIcon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (Branch $record): string => __('Numbers of :branch', ['branch' => $record->name]))
            ->modalDescription(__('Leave one empty to use the gym\'s.'))
            ->visible(fn (Branch $record): bool => Gate::allows('setRules', $record))
            ->fillForm(fn (Branch $record): array => BranchRules::of($record)->only(array_column(self::rules(), 'value')))
            ->schema(fn (Branch $record): array => array_map(fn (GymRule $rule): TextInput => TextInput::make($rule->value)
                ->label(__($rule->label()))
                ->integer()
                ->minValue($rule->least())
                ->maxValue($rule->most())
                ->suffix(GymRulesAction::unitOf($rule))
                ->placeholder(self::sameAsTheGym($rule, $record))
                ->helperText(__('From :least to :most.', ['least' => $rule->least(), 'most' => $rule->most()])), self::rules()))
            ->action(function (array $data, Branch $record): void {
                Gate::authorize('setRules', $record);
                $values = [];

                foreach (self::rules() as $rule) {
                    $values[$rule->value] = filled($data[$rule->value] ?? null) ? (int) $data[$rule->value] : null;
                }

                BranchRules::of($record)->set($values, app(CurrentStaff::class)->get());
                Notification::make()->success()->title(__('Saved.'))->send();
            });
    }
}

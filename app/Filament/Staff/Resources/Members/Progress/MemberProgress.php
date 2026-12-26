<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Members\Progress;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Training\Enums\Measure;
use App\Domains\Training\Exceptions\ProgressRefused;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * A member's progress on their page (ADR 0074): the latest of each measure
 * with the change since the first, BMI, goals and the entries, and the
 * actions to record, set goals, stop them and delete entries. Only for staff
 * who may track the member: owners, managers at their branch and their
 * trainers.
 */
final class MemberProgress
{
    /** How many entries the page lists. */
    private const ENTRIES_SHOWN = 12;

    /**
     * The latest and first values, looked up once for the page and again
     * after any entry changes.
     *
     * @var array<string, array{latest: array<string, array{value: float, taken_on: CarbonImmutable}>, first: array<string, array{value: float, taken_on: CarbonImmutable}>}>
     */
    private static array $values = [];

    public static function mayTrack(Member $member): bool
    {
        return Gate::allows('track', [Measurement::class, $member]);
    }

    public static function section(): Section
    {
        return Section::make(__('Progress'))
            ->description(__('Body measurements and goals, seen only by the member, their trainers, owners and managers.'))
            ->icon(Heroicon::OutlinedChartBar)
            ->collapsible()
            ->visible(fn (Member $record): bool => self::mayTrack($record))
            ->schema([
                Grid::make(['default' => 2, 'lg' => 5])->schema([
                    ...array_map(fn (Measure $measure): TextEntry => TextEntry::make("latest_{$measure->value}")
                        ->label(__($measure->label()))
                        ->weight(FontWeight::Bold)
                        ->visible(fn (Member $record): bool => isset(self::latest($record)[$measure->value]))
                        ->state(fn (Member $record): string => $measure->format(self::latest($record)[$measure->value]['value'] ?? 0))
                        ->helperText(fn (Member $record): ?string => self::changeOf($record, $measure)), Measure::cases()),
                    TextEntry::make('bmi')->label(__('BMI'))
                        ->weight(FontWeight::Bold)
                        ->visible(fn (Member $record): bool => self::bmiOf($record) !== null)
                        ->state(fn (Member $record): string => number_format((float) self::bmiOf($record), 1)),
                ]),
                TextEntry::make('goals')->label(__('Goals'))
                    ->state(fn (Member $record): array => self::goalLinesOf($record))
                    ->placeholder(__('No goals yet.'))
                    ->listWithLineBreaks()
                    ->bulleted(),
                TextEntry::make('entries')->label(__('Measurements'))
                    ->state(fn (Member $record): array => self::entryLinesOf($record))
                    ->placeholder(__('Nothing measured yet. Record the first with Progress > Record measurements.'))
                    ->listWithLineBreaks()
                    ->bulleted(),
            ]);
    }

    /**
     * Record measurements, set and stop goals, and delete an entry. A group
     * in the header isn't given the record, so the page passes it.
     */
    public static function actions(Member $member): ActionGroup
    {
        return ActionGroup::make([
            self::recordAction(),
            self::setGoalAction(),
            self::stopGoalAction(),
            self::deleteAction(),
        ])
            ->label(__('Progress'))
            ->icon(Heroicon::OutlinedChartBar)
            ->color('gray')
            ->button()
            ->visible(fn (): bool => ! $member->trashed() && self::mayTrack($member));
    }

    private static function recordAction(): Action
    {
        return Action::make('recordMeasurements')
            ->label(__('Record measurements'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->visible(fn (Member $record): bool => Gate::allows('record', [Measurement::class, $record]))
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalDescription(fn (Member $record): string => __('Fill in what was measured for :name; leave the rest empty. A goal reached is marked and the member told.', ['name' => $record->full_name]))
            ->schema([
                DatePicker::make('taken_on')->hint(Dates::otherCalendarHint())
                    ->label(__('Taken on'))
                    ->required()
                    ->native(false)
                    ->displayFormat('j M Y')
                    ->maxDate(self::today()->toDateString())
                    ->default(self::today()->toDateString()),
                Grid::make(['default' => 2, 'md' => 5])->schema(array_map(fn (Measure $measure): TextInput => TextInput::make($measure->value)
                    ->label(__($measure->label()))
                    ->numeric()
                    ->step($measure->decimals() === 0 ? 1 : 0.1)
                    ->minValue($measure->least())
                    ->maxValue($measure->most())
                    ->suffix($measure->unit()), Measure::cases())),
                TextInput::make('note')->label(__('Note'))->maxLength(500)->placeholder(__('Before breakfast')),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                try {
                    Measurement::record($record, CarbonImmutable::parse((string) $data['taken_on']), $data, self::staff(), $data['note'] ?? null);
                } catch (ProgressRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Measurements recorded.'))->send();
            });
    }

    private static function setGoalAction(): Action
    {
        return Action::make('setGoal')
            ->label(__('Set goal'))
            ->icon(Heroicon::OutlinedFlag)
            ->visible(fn (Member $record): bool => Gate::allows('record', [Measurement::class, $record]))
            ->modalIcon(Heroicon::OutlinedFlag)
            ->modalDescription(__('A target for one measure, from its latest value, by a day if you like. The member is told when a measurement reaches it.'))
            ->schema(fn (Member $record): array => [
                Select::make('measure')->label(__('Measure'))
                    ->required()
                    ->native(false)
                    ->live()
                    ->options(collect(self::latest($record))
                        ->mapWithKeys(fn (array $latest, string $measure): array => [$measure => __(Measure::from($measure)->label()).' ('.__('now :value', ['value' => Measure::from($measure)->format($latest['value'])]).')'])
                        ->all()),
                Grid::make(2)->schema([
                    TextInput::make('target')->label(__('Target'))
                        ->required()
                        ->numeric()
                        ->suffix(fn (Get $get): string => Measure::tryFrom((string) $get('measure'))?->unit() ?? ''),
                    DatePicker::make('by_on')->hint(Dates::otherCalendarHint())
                        ->label(__('By'))
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->minDate(self::today()->toDateString())
                        ->helperText(__('Leave it empty for no day.')),
                ]),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                try {
                    ProgressGoal::set($record, Measure::from((string) $data['measure']), (float) $data['target'], filled($data['by_on'] ?? null) ? CarbonImmutable::parse((string) $data['by_on']) : null, self::staff());
                } catch (ProgressRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Goal set.'))->send();
            });
    }

    private static function stopGoalAction(): Action
    {
        return Action::make('stopGoal')
            ->label(__('Stop goal'))
            ->icon(Heroicon::OutlinedStopCircle)
            ->modalIcon(Heroicon::OutlinedStopCircle)
            ->modalDescription(__('The goal is no longer followed. It stays in the member\'s history.'))
            ->visible(fn (Member $record): bool => ProgressGoal::query()->where('member_id', $record->id)->open()->exists())
            ->schema(fn (Member $record): array => [
                Select::make('goal_id')->label(__('Goal'))
                    ->required()
                    ->native(false)
                    ->options(ProgressGoal::query()->where('member_id', $record->id)->open()->orderBy('id')->get()
                        ->mapWithKeys(fn (ProgressGoal $goal): array => [$goal->id => self::goalLine($goal)])
                        ->all()),
            ])
            ->action(function (array $data, Member $record, Action $action): void {
                try {
                    ProgressGoal::query()->where('member_id', $record->id)->findOrFail((int) $data['goal_id'])->stop();
                } catch (ProgressRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Goal stopped.'))->send();
            });
    }

    private static function deleteAction(): Action
    {
        return Action::make('deleteMeasurement')
            ->label(__('Delete a measurement'))
            ->icon(Heroicon::OutlinedTrash)
            ->modalIcon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->modalDescription(__('For an entry recorded by mistake. You can delete those you recorded; owners and managers any.'))
            ->visible(fn (Member $record): bool => self::deletable($record) !== [])
            ->schema(fn (Member $record): array => [
                Select::make('measurement_id')->label(__('Measurement'))
                    ->required()
                    ->native(false)
                    ->options(self::deletable($record)),
            ])
            ->action(function (array $data, Member $record): void {
                $measurement = Measurement::query()->where('member_id', $record->id)->findOrFail((int) $data['measurement_id']);
                Gate::authorize('delete', $measurement);
                $measurement->delete();

                Notification::make()->success()->title(__('Measurement deleted.'))->send();
            });
    }

    /**
     * The recent entries the staff member may delete, by id.
     *
     * @return array<int, string>
     */
    private static function deletable(Member $member): array
    {
        return self::recentEntries($member)
            ->filter(fn (Measurement $measurement): bool => Gate::allows('delete', $measurement))
            ->mapWithKeys(fn (Measurement $measurement): array => [$measurement->id => self::entryLine($measurement)])
            ->all();
    }

    /**
     * "−2.5 kg since 1 Oct 2026", or null with one value only.
     */
    private static function changeOf(Member $member, Measure $measure): ?string
    {
        $first = self::first($member)[$measure->value] ?? null;
        $latest = self::latest($member)[$measure->value] ?? null;

        if ($first === null || $latest === null || $first['taken_on']->equalTo($latest['taken_on'])) {
            return null;
        }

        $change = round($latest['value'] - $first['value'], $measure->decimals());
        $sign = $change > 0 ? '+' : ($change < 0 ? '−' : '');

        return __(':change since :date', ['change' => $sign.$measure->format(abs($change)), 'date' => Dates::short($first['taken_on'])]);
    }

    private static function bmiOf(Member $member): ?float
    {
        $latest = self::latest($member);

        return isset($latest['weight'], $latest['height']) ? Measurement::bmiFrom($latest['weight']['value'], $latest['height']['value']) : null;
    }

    /**
     * @return list<string>
     */
    private static function goalLinesOf(Member $member): array
    {
        return ProgressGoal::query()->where('member_id', $member->id)->orderByRaw('reached_at IS NULL AND stopped_at IS NULL DESC')->orderByDesc('id')->limit(10)->get()
            ->map(fn (ProgressGoal $goal): string => self::goalLine($goal, self::latest($member)[$goal->measure->value]['value'] ?? null))
            ->values()
            ->all();
    }

    /**
     * "Weight: 82.0 kg to 75.0 kg by 1 Mar 2027, 50% there (Active)".
     */
    private static function goalLine(ProgressGoal $goal, ?float $now = null): string
    {
        $line = __(':measure: :from to :target', [
            'measure' => __($goal->measure->label()),
            'from' => $goal->measure->format($goal->start_value),
            'target' => $goal->measure->format($goal->target),
        ]);

        if ($goal->by_on !== null) {
            $line .= ' '.__('by :date', ['date' => Dates::short($goal->by_on)]);
        }

        if ($now !== null && $goal->reached_at === null) {
            $line .= ', '.__(':percent% there', ['percent' => (int) round($goal->progressAt($now) * 100)]);
        }

        return $line.' ('.__($goal->statusOn(self::today())->label()).')';
    }

    /**
     * @return list<string>
     */
    private static function entryLinesOf(Member $member): array
    {
        return self::recentEntries($member)->map(fn (Measurement $measurement): string => self::entryLine($measurement))->values()->all();
    }

    /**
     * "17 Dec 2026: Weight 74.8 kg, Waist 88.5 cm, by Abebe (Before breakfast)".
     */
    private static function entryLine(Measurement $measurement): string
    {
        $values = implode(', ', array_map(
            fn (string $measure, float $value): string => __(Measure::from($measure)->label()).' '.Measure::from($measure)->format($value),
            array_keys($measurement->values()),
            $measurement->values(),
        ));
        $by = $measurement->recorded_by_staff_id === null ? __('by the member') : __('by :name', ['name' => (string) $measurement->recordedBy?->user?->name]);

        return Dates::short($measurement->taken_on).": {$values}, {$by}".($measurement->note === null ? '' : " ({$measurement->note})");
    }

    /**
     * @return Collection<int, Measurement>
     */
    private static function recentEntries(Member $member): Collection
    {
        return Measurement::query()->where('member_id', $member->id)->with('recordedBy.user')->orderByDesc('taken_on')->orderByDesc('id')->limit(self::ENTRIES_SHOWN)->get();
    }

    /**
     * @return array<string, array{value: float, taken_on: CarbonImmutable}>
     */
    private static function latest(Member $member): array
    {
        return self::valuesOf($member)['latest'];
    }

    /**
     * @return array<string, array{value: float, taken_on: CarbonImmutable}>
     */
    private static function first(Member $member): array
    {
        return self::valuesOf($member)['first'];
    }

    /**
     * @return array{latest: array<string, array{value: float, taken_on: CarbonImmutable}>, first: array<string, array{value: float, taken_on: CarbonImmutable}>}
     */
    private static function valuesOf(Member $member): array
    {
        $entries = Measurement::query()->where('member_id', $member->id);
        $key = $member->id.':'.(clone $entries)->count().':'.(int) (clone $entries)->max('id');

        return self::$values[$key] ??= ['latest' => Measurement::latestOf($member), 'first' => Measurement::firstOf($member)];
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

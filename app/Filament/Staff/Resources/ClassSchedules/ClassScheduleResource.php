<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassSchedules;

use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Organizations\Trainers\BusyTime;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassSchedules\Pages\ListClassSchedules;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The weekly class timetable (ADR 0055): each slot repeats on its weekday,
 * and its classes are made two weeks ahead, never on a day the branch is
 * closed. Owners and managers add slots and take them off; taking one off
 * cancels its classes still to come.
 */
class ClassScheduleResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = ClassSchedule::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Classes;

    protected static ?int $navigationSort = 2;

    public static function getModelLabel(): string
    {
        return __('timetable slot');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Timetable');
    }

    public static function getNavigationLabel(): string
    {
        return __('Timetable');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedTableCells, __('Nothing on the timetable yet'), __('Add a weekly class, such as Boxing on Mondays at 18:00. Its classes are put on the timetable two weeks ahead.'))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('weekday')->orderBy('starts_at'))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['classType', 'branch', 'trainer.user']))
            ->columns([
                TextColumn::make('classType.name')->label(__('Class'))->weight(FontWeight::SemiBold)
                    ->description(fn (ClassSchedule $record): ?string => $record->room),
                TextColumn::make('weekday')->label(__('When'))
                    ->formatStateUsing(fn (ClassSchedule $record): string => Dates::weekday($record->weekday).' '.substr($record->starts_at, 0, 5))
                    ->description(fn (ClassSchedule $record): string => __(':count minutes', ['count' => $record->minutes])),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                TextColumn::make('trainer.user.name')->label(__('Trainer'))->placeholder(__('None')),
                TextColumn::make('capacity')->label(__('Places'))->numeric()->alignEnd(),
                TextColumn::make('starts_on')->label(__('Runs'))
                    ->formatStateUsing(fn (ClassSchedule $record): string => $record->ends_on === null
                        ? __('From :from', ['from' => Dates::short($record->starts_on)])
                        : __(':from to :to', ['from' => Dates::short($record->starts_on), 'to' => Dates::short($record->ends_on)]))
                    ->toggleable(),
                TextColumn::make('status')->label(__('Status'))
                    ->badge()
                    ->state(fn (ClassSchedule $record): string => self::isRunning($record) ? __('On the timetable') : __('Taken off'))
                    ->color(fn (ClassSchedule $record): string => self::isRunning($record) ? 'success' : 'gray'),
            ])
            ->filters([
                TernaryFilter::make('running')->label(__('Status'))
                    ->native(false)
                    ->placeholder(__('All'))
                    ->trueLabel(__('On the timetable'))
                    ->falseLabel(__('Taken off'))
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('stopped_at')->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', self::today()->toDateString())),
                        false: fn (Builder $query): Builder => $query->where(fn (Builder $query) => $query->whereNotNull('stopped_at')->orWhere('ends_on', '<', self::today()->toDateString())),
                    ),
                SelectFilter::make('class_type')->label(__('Class'))
                    ->native(false)
                    ->relationship('classType', 'name', fn (Builder $query): Builder => $query->withoutGlobalScope(SoftDeletingScope::class)),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::theirBranches($query)),
                SelectFilter::make('weekday')->label(__('Weekday'))
                    ->native(false)
                    ->options(collect(range(1, 7))->mapWithKeys(fn (int $weekday): array => [$weekday => Dates::weekday($weekday)])->all()),
            ])
            ->recordActions([
                Action::make('stop')->label(__('Take off'))
                    ->icon(Heroicon::OutlinedXCircle)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalIcon(Heroicon::OutlinedXCircle)
                    ->modalDescription(__('No more classes are made from it, and its classes still to come are cancelled; their members are told.'))
                    ->visible(fn (ClassSchedule $record): bool => $record->stopped_at === null && Gate::allows('stop', $record))
                    ->action(function (ClassSchedule $record, Action $action): void {
                        try {
                            $record->stop(app(CurrentStaff::class)->get(), CarbonImmutable::now());
                        } catch (ClassRefused $refusal) {
                            Refusals::halt($action, $refusal);
                        }

                        Notification::make()->success()->title(__('Taken off the timetable.'))->send();
                    }),
            ]);
    }

    /**
     * The staff member's branches only.
     *
     * @return Builder<ClassSchedule>
     */
    public static function getEloquentQuery(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return ClassSchedule::query()->when($branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $branchIds));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClassSchedules::route('/'),
        ];
    }

    /**
     * Add a weekly class to the timetable.
     */
    public static function addAction(): Action
    {
        return Action::make('addToTimetable')->label(__('Add to timetable'))
            ->icon(Heroicon::OutlinedPlus)
            ->modalIcon(Heroicon::OutlinedTableCells)
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription(__('A class every week on the same day and time. Its classes are put on the timetable two weeks ahead, never on a day the branch is closed.'))
            ->visible(fn (): bool => Gate::allows('create', ClassSchedule::class))
            ->schema(self::classFields(weekly: true))
            ->action(function (array $data, Action $action): void {
                try {
                    ClassSchedule::start(
                        ClassType::query()->findOrFail((int) $data['class_type_id']),
                        Branch::query()->findOrFail((int) $data['branch_id']),
                        filled($data['trainer_staff_id'] ?? null) ? Staff::query()->findOrFail((int) $data['trainer_staff_id']) : null,
                        (int) $data['weekday'],
                        substr((string) $data['starts_at'], 0, 5),
                        (int) $data['minutes'],
                        (int) $data['capacity'],
                        $data['room'] ?? null,
                        CarbonImmutable::parse((string) $data['starts_on']),
                        filled($data['ends_on'] ?? null) ? CarbonImmutable::parse((string) $data['ends_on']) : null,
                        app(CurrentStaff::class)->get(),
                        CarbonImmutable::now(),
                    );
                } catch (ClassRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Added to the timetable.'))->send();
            });
    }

    /**
     * The fields of a class, weekly or on a day: class, branch, trainer,
     * when, length, places and room.
     *
     * @return list<Section>
     */
    public static function classFields(bool $weekly, ?int $groupClassId = null): array
    {
        return [
            Section::make(__('Class'))
                ->icon(Heroicon::OutlinedSquares2x2)
                ->columns(2)
                ->schema([
                    Select::make('class_type_id')->label(__('Class'))
                        ->required()
                        ->native(false)
                        ->options(fn (): array => ClassType::query()->orderBy('name')->pluck('name', 'id')->all()),
                    Select::make('branch_id')->label(__('Branch'))
                        ->required()
                        ->native(false)
                        ->live()
                        ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all()),
                    Select::make('trainer_staff_id')->label(__('Trainer'))
                        ->native(false)
                        ->placeholder(__('No trainer'))
                        ->helperText($weekly ? __('A trainer taken on any of its days in the coming year is refused, with the days named.') : __('Trainers taken then are marked.'))
                        ->options(fn (Get $get): array => $weekly
                            ? self::trainersAt($get('branch_id'))
                            : self::trainersAt($get('branch_id'), $get('day'), $get('starts_at'), $get('minutes'), $groupClassId)),
                    TextInput::make('room')->label(__('Room'))->maxLength(100)->placeholder(__('Studio 1')),
                ]),
            Section::make(__('When'))
                ->icon(Heroicon::OutlinedCalendarDays)
                ->schema([
                    Grid::make(3)->schema([
                        ...($weekly
                            ? [Select::make('weekday')->label(__('Weekday'))->required()->native(false)->options(collect(range(1, 7))->mapWithKeys(fn (int $weekday): array => [$weekday => Dates::weekday($weekday)])->all())]
                            : [DatePicker::make('day')->hint(Dates::otherCalendarHint())->live()->label(__('Day'))->required()->native(false)->displayFormat('j M Y')->minDate(self::today()->toDateString())->default(self::today()->toDateString())]),
                        TimePicker::make('starts_at')->label(__('Time'))->required()->seconds(false)->default('18:00')->live(onBlur: true),
                        Select::make('minutes')->label(__('Length'))
                            ->required()
                            ->native(false)
                            ->default(60)
                            ->live()
                            ->options(collect(GroupClass::LENGTHS)->mapWithKeys(fn (int $minutes): array => [$minutes => __(':count minutes', ['count' => $minutes])])->all()),
                    ]),
                    Grid::make(3)->schema([
                        TextInput::make('capacity')->label(__('Places'))->required()->integer()->minValue(1)->maxValue(GroupClass::MOST_PLACES)->default(20)->suffix(__('places')),
                        ...($weekly
                            ? [
                                DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->live()->label(__('First day'))->required()->native(false)->displayFormat('j M Y')->default(self::today()->toDateString()),
                                DatePicker::make('ends_on')->hint(Dates::otherCalendarHint())->live()->label(__('Last day'))->native(false)->displayFormat('j M Y')->afterOrEqual('starts_on')->placeholder(__('No end')),
                            ]
                            : []),
                    ]),
                ]),
        ];
    }

    /**
     * The trainers who work at the branch, by name; given a class's day, time
     * and length, those taken then (ADR 0056) are marked, leaving out the
     * class being changed.
     *
     * @return array<int, string>
     */
    public static function trainersAt(mixed $branchId, mixed $day = null, mixed $time = null, mixed $minutes = null, ?int $groupClassId = null): array
    {
        $branch = is_numeric($branchId) ? Branch::query()->find((int) $branchId) : null;

        if ($branch === null) {
            return [];
        }

        $startsAt = is_string($day) && $day !== '' && is_string($time) && $time !== '' && is_numeric($minutes)
            ? CarbonImmutable::parse($day.' '.substr($time, 0, 5), app(CurrentOrganization::class)->get()->timezone)
            : null;
        $leavingOut = $groupClassId === null ? [] : [BusyTime::GROUP_CLASS.':'.$groupClassId];

        return Staff::query()->where('role', StaffRole::Trainer)->with('user')->get()
            ->filter(fn (Staff $staff): bool => $staff->worksAt($branch))
            ->mapWithKeys(fn (Staff $staff): array => [$staff->id => $startsAt !== null && GroupClass::refusalOfTheTrainer($staff, $startsAt, (int) $minutes, $leavingOut) !== null
                ? __(':name (taken then)', ['name' => (string) $staff->user?->name])
                : (string) $staff->user?->name])
            ->sort()
            ->all();
    }

    private static function isRunning(ClassSchedule $schedule): bool
    {
        return $schedule->stopped_at === null && ($schedule->ends_on === null || ! $schedule->ends_on->lessThan(self::today()));
    }

    /**
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    private static function theirBranches(Builder $query): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? $query : $query->whereKey($branchIds);
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

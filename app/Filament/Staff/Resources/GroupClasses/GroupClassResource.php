<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\GroupClasses;

use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassSchedules\ClassScheduleResource;
use App\Filament\Staff\Resources\GroupClasses\Pages\ListGroupClasses;
use App\Filament\Staff\Resources\GroupClasses\Pages\ViewGroupClass;
use App\Filament\Staff\Resources\GroupClasses\RelationManagers\BookingsRelationManager;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * The classes on the timetable (ADR 0055): today's, the week's and those
 * past, each with its page. Owners and managers add one-off classes, and
 * change or cancel one on its own; its members are told. Staff see the
 * classes at their branches; a trainer only those they teach, as My classes.
 */
class GroupClassResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = GroupClass::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Classes;

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return __('class');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Classes');
    }

    public static function getNavigationLabel(): string
    {
        return self::isTrainer() ? __('My classes') : __('Classes');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Class'))
                ->icon(Heroicon::OutlinedUserGroup)
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextEntry::make('classType.name')->label(__('Class'))->weight(FontWeight::SemiBold)->badge()->color('primary'),
                    TextEntry::make('starts_at')->label(__('When'))->state(fn (GroupClass $record): string => self::whenOf($record)),
                    TextEntry::make('minutes')->label(__('Length'))->formatStateUsing(fn (int $state): string => __(':count minutes', ['count' => $state])),
                    TextEntry::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                    TextEntry::make('room')->label(__('Room'))->placeholder(__('None')),
                    TextEntry::make('trainer.user.name')->label(__('Trainer'))->placeholder(__('No trainer')),
                    TextEntry::make('capacity')->label(__('Places'))
                        ->formatStateUsing(fn (GroupClass $record): string => __(':booked of :capacity places taken, :waiting waiting.', ['booked' => $record->bookedCount(), 'capacity' => $record->capacity, 'waiting' => $record->waitingCount()])),
                    TextEntry::make('status')->label(__('Status'))
                        ->badge()
                        ->state(fn (GroupClass $record): string => self::statusOf($record))
                        ->color(fn (GroupClass $record): string => self::colorOf($record)),
                    TextEntry::make('cancel_reason')->label(__('Why it was cancelled'))->visible(fn (GroupClass $record): bool => $record->cancelled_at !== null),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedUserGroup, __('No classes here'), __('Put classes on the Timetable, add a one-off class, or change the filters.'))
            ->defaultSort('starts_at')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['classType', 'branch', 'trainer.user']))
            ->columns([
                TextColumn::make('starts_at')->label(__('When'))
                    ->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn (GroupClass $record): string => self::whenOf($record))
                    ->description(fn (GroupClass $record): string => __(':count minutes', ['count' => $record->minutes]))
                    ->sortable(),
                TextColumn::make('classType.name')->label(__('Class'))->badge()->color('primary'),
                TextColumn::make('trainer.user.name')->label(__('Trainer'))->placeholder(__('No trainer')),
                TextColumn::make('places')->label(__('Places'))
                    ->state(fn (GroupClass $record): string => "{$record->bookedCount()}/{$record->capacity}")
                    ->description(fn (GroupClass $record): ?string => $record->waitingCount() > 0 ? __(':count waiting', ['count' => $record->waitingCount()]) : null)
                    ->badge()
                    ->color(fn (GroupClass $record): string => $record->bookedCount() >= $record->capacity ? 'warning' : 'gray')
                    ->alignEnd(),
                TextColumn::make('status')->label(__('Status'))
                    ->badge()
                    ->state(fn (GroupClass $record): string => self::statusOf($record))
                    ->color(fn (GroupClass $record): string => self::colorOf($record)),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray')->toggleable(),
                TextColumn::make('room')->label(__('Room'))->placeholder(__('None'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('when')->label(__('When'))
                    ->native(false)
                    ->options([
                        'today' => __('Today'),
                        'tomorrow' => __('Tomorrow'),
                        'next_7_days' => __('The next 7 days'),
                        'coming' => __('Still to come'),
                        'past' => __('Past'),
                    ])
                    ->default('coming')
                    ->query(fn (Builder $query, array $data): Builder => self::when($query, $data['value'] ?? null)),
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(['running' => __('Going ahead'), 'cancelled' => __('Cancelled')])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'running' => $query->whereNull('cancelled_at'),
                        'cancelled' => $query->whereNotNull('cancelled_at'),
                        default => $query,
                    }),
                SelectFilter::make('class_type')->label(__('Class'))
                    ->native(false)
                    ->relationship('classType', 'name', fn (Builder $query): Builder => $query->withoutGlobalScope(SoftDeletingScope::class)),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::theirBranches($query)),
                SelectFilter::make('trainer')->label(__('Trainer'))
                    ->native(false)
                    ->visible(fn (): bool => ! self::isTrainer())
                    ->options(fn (): array => ['none' => __('No trainer')] + Staff::query()->withTrashed()->where('role', StaffRole::Trainer)->with('user')->get()
                        ->mapWithKeys(fn (Staff $staff): array => [$staff->id => (string) $staff->user?->name])->sort()->all())
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        ($data['value'] ?? null) === 'none' => $query->whereNull('trainer_staff_id'),
                        filled($data['value'] ?? null) => $query->where('trainer_staff_id', (int) $data['value']),
                        default => $query,
                    }),
                Tables::dateRange('day', 'starts_at', __('Day'), isMoment: true),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * @return Builder<GroupClass>
     */
    public static function getEloquentQuery(): Builder
    {
        return GroupClass::query()->withPlaceCounts()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getRelations(): array
    {
        return [
            BookingsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListGroupClasses::route('/'),
            'view' => ViewGroupClass::route('/{record}'),
        ];
    }

    /**
     * Add a class on one day, not from the weekly timetable.
     */
    public static function addOneOffAction(): Action
    {
        return Action::make('addOneOff')->label(__('Add a one-off class'))
            ->icon(Heroicon::OutlinedPlus)
            ->modalIcon(Heroicon::OutlinedUserGroup)
            ->modalWidth(Width::TwoExtraLarge)
            ->visible(fn (): bool => Gate::allows('create', GroupClass::class))
            ->schema(ClassScheduleResource::classFields(weekly: false))
            ->action(function (array $data, Action $action): void {
                try {
                    $groupClass = GroupClass::addOneOff(
                        ClassType::query()->findOrFail((int) $data['class_type_id']),
                        Branch::query()->findOrFail((int) $data['branch_id']),
                        filled($data['trainer_staff_id'] ?? null) ? Staff::query()->findOrFail((int) $data['trainer_staff_id']) : null,
                        self::momentOf((string) $data['day'], (string) $data['starts_at']),
                        (int) $data['minutes'],
                        (int) $data['capacity'],
                        $data['room'] ?? null,
                        CarbonImmutable::now(),
                    );
                } catch (ClassRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Class added for :when.', ['when' => self::whenOf($groupClass)]))->send();
            });
    }

    /**
     * Change one class: its trainer, day, time, length, places or room.
     */
    public static function changeAction(): Action
    {
        return Action::make('change')->label(__('Change'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::TwoExtraLarge)
            ->color('gray')
            ->modalDescription(__('Only this class changes. Booked members are told when it moves or its trainer changes.'))
            ->visible(fn (GroupClass $record): bool => $record->cancelled_at === null && $record->starts_at->isFuture() && Gate::allows('update', $record))
            ->fillForm(fn (GroupClass $record): array => [
                'class_type_id' => $record->class_type_id,
                'branch_id' => $record->branch_id,
                'trainer_staff_id' => $record->trainer_staff_id,
                'room' => $record->room,
                'day' => $record->starts_at->setTimezone(self::gymTimezone())->toDateString(),
                'starts_at' => $record->starts_at->setTimezone(self::gymTimezone())->format('H:i'),
                'minutes' => $record->minutes,
                'capacity' => $record->capacity,
            ])
            ->schema(fn (GroupClass $record): array => ClassScheduleResource::classFields(weekly: false, groupClassId: $record->id))
            ->action(function (array $data, GroupClass $record, Action $action): void {
                try {
                    $record->change(
                        filled($data['trainer_staff_id'] ?? null) ? Staff::query()->findOrFail((int) $data['trainer_staff_id']) : null,
                        self::momentOf((string) $data['day'], (string) $data['starts_at']),
                        (int) $data['minutes'],
                        (int) $data['capacity'],
                        $data['room'] ?? null,
                        CarbonImmutable::now(),
                    );
                } catch (ClassRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Class changed.'))->send();
            });
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancelClass')->label(__('Cancel class'))
            ->icon(Heroicon::OutlinedXCircle)
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (GroupClass $record): string => __('The class on :when is cancelled. Its booked and waiting members are told.', ['when' => self::whenOf($record)]))
            ->visible(fn (GroupClass $record): bool => $record->cancelled_at === null && $record->starts_at->isFuture() && Gate::allows('update', $record))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(500)->placeholder(__('The trainer is ill')),
            ])
            ->action(function (array $data, GroupClass $record, Action $action): void {
                try {
                    $record->cancel(app(CurrentStaff::class)->get(), (string) $data['reason'], CarbonImmutable::now());
                } catch (ClassRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Class cancelled.'))->send();
            });
    }

    /**
     * "ዓርብ፣ ኅዳር 18 (27/11) 18:00", or "Fri 27 Nov 18:00", in the gym's time.
     */
    public static function whenOf(GroupClass $groupClass): string
    {
        $local = $groupClass->starts_at->setTimezone(self::gymTimezone());

        return Dates::dayOfWeek($local).' '.$local->format('H:i');
    }

    private static function statusOf(GroupClass $groupClass): string
    {
        return match (true) {
            $groupClass->cancelled_at !== null => __('Cancelled'),
            $groupClass->endsAt()->isPast() => __('Finished'),
            $groupClass->starts_at->isPast() => __('On now'),
            default => __('Coming'),
        };
    }

    private static function colorOf(GroupClass $groupClass): string
    {
        return match (true) {
            $groupClass->cancelled_at !== null => 'danger',
            $groupClass->endsAt()->isPast() => 'gray',
            $groupClass->starts_at->isPast() => 'warning',
            default => 'success',
        };
    }

    private static function momentOf(string $day, string $time): CarbonImmutable
    {
        return CarbonImmutable::parse($day.' '.substr($time, 0, 5), self::gymTimezone());
    }

    /**
     * @param  Builder<GroupClass>  $query
     * @return Builder<GroupClass>
     */
    private static function when(Builder $query, mixed $value): Builder
    {
        $today = CarbonImmutable::now(self::gymTimezone())->startOfDay();

        return match ($value) {
            'today' => $query->where('starts_at', '>=', $today->utc())->where('starts_at', '<', $today->addDay()->utc()),
            'tomorrow' => $query->where('starts_at', '>=', $today->addDay()->utc())->where('starts_at', '<', $today->addDays(2)->utc()),
            'next_7_days' => $query->where('starts_at', '>=', $today->utc())->where('starts_at', '<', $today->addDays(7)->utc()),
            'coming' => $query->where('starts_at', '>=', $today->utc()),
            'past' => $query->where('starts_at', '<', CarbonImmutable::now()),
            default => $query,
        };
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

    private static function isTrainer(): bool
    {
        $currentStaff = app(CurrentStaff::class);

        return $currentStaff->has() && $currentStaff->get()->role === StaffRole::Trainer;
    }

    private static function gymTimezone(): string
    {
        return app(CurrentOrganization::class)->get()->timezone;
    }
}

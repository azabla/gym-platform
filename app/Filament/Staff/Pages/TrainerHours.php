<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Filament\Staff\Actions\AskForTimeOffAction;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Forms\LeaveKindField;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * When each trainer works (ADR 0054): their week, by weekday and branch, and
 * their time off ahead. Owners and managers set the hours; trainers add their
 * own time off, and see only themselves here, as My hours. Every staff
 * member sees the week, so the desk knows who is in.
 */
class TrainerHours extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Training;

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Trainer hours';

    protected ?string $subheading = 'When each trainer works, and their time off. Sessions are booked only then; a trainer without hours whenever the branch is open.';

    /**
     * The trainers' hours and time off ahead, looked up once for the page.
     *
     * @var array{hours: Collection<int, Collection<int, TrainerHour>>, timeOff: Collection<int, Collection<int, TrainerTimeOff>>}|null
     */
    private ?array $week = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', TrainerHour::class);
    }

    public static function getNavigationLabel(): string
    {
        return self::isTrainer() ? __('My hours') : __('Trainer hours');
    }

    public function getTitle(): string
    {
        return self::isTrainer() ? __('My hours') : __('Trainer hours');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        // A trainer asks for their own time off (ADR 0085).
        return [AskForTimeOffAction::make()->visible(fn (): bool => self::isTrainer() && Gate::allows('askForLeave', LeaveRequest::class))];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedClock, __('No trainers yet'), __('Add staff with the Trainer role to set their hours.'))
            ->query(fn (): Builder => $this->trainers())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'branches']))
            ->paginated(false)
            ->columns([
                TextColumn::make('user.name')->label(__('Trainer'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Staff $record): string => $record->works_at_all_branches ? __('Every branch') : $record->branches->sortBy('name')->pluck('name')->implode(', ')),
                TextColumn::make('week')->label(__('Week'))
                    ->state(fn (Staff $record): array => $this->weekOf($record))
                    ->listWithLineBreaks()
                    ->badge()
                    ->color(fn (Staff $record): string => $this->hoursOf($record)->isEmpty() ? 'gray' : 'info'),
                TextColumn::make('time_off')->label(__('Time off ahead'))
                    ->state(fn (Staff $record): array => $this->timeOffOf($record)->map(fn (TrainerTimeOff $timeOff): string => self::describeTimeOff($timeOff))->all())
                    ->listWithLineBreaks()
                    ->badge()
                    ->color('warning')
                    ->placeholder(__('None')),
            ])
            ->filters([
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->visible(fn (): bool => ! self::isTrainer())
                    ->options(fn (): array => self::theirBranches()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $query) => $query->where('works_at_all_branches', true)->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey((int) $data['value'])))
                        : $query),
            ])
            ->recordActions([
                $this->setHoursAction(),
                $this->addTimeOffAction(),
                $this->removeTimeOffAction(),
            ]);
    }

    private function setHoursAction(): Action
    {
        return Action::make('setHours')->label(__('Set hours'))
            ->icon(Heroicon::OutlinedClock)
            ->modalIcon(Heroicon::OutlinedClock)
            ->modalWidth(Width::ThreeExtraLarge)
            ->color('gray')
            ->modalDescription(fn (Staff $record): string => __('When :name works, by weekday and branch. Leave it empty to let them be booked whenever the branch is open.', ['name' => (string) $record->user?->name]))
            ->visible(fn (Staff $record): bool => Gate::allows('setFor', [TrainerHour::class, $record]))
            ->fillForm(fn (Staff $record): array => ['hours' => $this->hoursOf($record)->map(fn (TrainerHour $hour): array => [
                'weekday' => $hour->weekday,
                'branch_id' => $hour->branch_id,
                'starts_at' => substr($hour->starts_at, 0, 5),
                'ends_at' => substr($hour->ends_at, 0, 5),
            ])->values()->all()])
            ->schema(fn (Staff $record): array => [
                Repeater::make('hours')
                    ->hiddenLabel()
                    ->addActionLabel(__('Add a window'))
                    ->columns(4)
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->itemLabel(fn (array $state): ?string => is_numeric($state['weekday'] ?? null) ? Dates::weekday((int) $state['weekday']) : null)
                    ->schema([
                        Select::make('weekday')->label(__('Weekday'))
                            ->native(false)
                            ->required()
                            ->live()
                            ->options(collect(range(1, 7))->mapWithKeys(fn (int $weekday): array => [$weekday => Dates::weekday($weekday)])->all()),
                        Select::make('branch_id')->label(__('Branch'))
                            ->native(false)
                            ->required()
                            ->options(fn (): array => $record->branchesWorkedAt()->pluck('name', 'id')->all()),
                        TimePicker::make('starts_at')->label(__('Starts at'))->seconds(false)->required()->prefixIcon(Heroicon::OutlinedSun),
                        TimePicker::make('ends_at')->label(__('Ends at'))->seconds(false)->required()->prefixIcon(Heroicon::OutlinedMoon)->after('starts_at')
                            ->validationMessages(['after' => __('The end must be later than the start, on the same day.')]),
                    ]),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                $week = array_values(array_map(fn (array $window): array => [
                    'weekday' => (int) $window['weekday'],
                    'branch_id' => (int) $window['branch_id'],
                    'starts_at' => substr((string) $window['starts_at'], 0, 5),
                    'ends_at' => substr((string) $window['ends_at'], 0, 5),
                ], (array) ($data['hours'] ?? [])));

                try {
                    TrainerHour::setFor($record, $week);
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->week = null;
                Notification::make()->success()->title(__('Hours saved for :name.', ['name' => (string) $record->user?->name]))->send();
            });
    }

    private function addTimeOffAction(): Action
    {
        return Action::make('addTimeOff')->label(__('Add time off'))
            ->icon(Heroicon::OutlinedSun)
            ->modalIcon(Heroicon::OutlinedSun)
            ->modalWidth(Width::Large)
            ->color('warning')
            ->modalDescription(fn (Staff $record): string => __('Days :name doesn\'t work. Sessions booked or asked for on them are cancelled, and the members are told.', ['name' => (string) $record->user?->name]))
            ->visible(fn (Staff $record): bool => Gate::allows('addFor', [TrainerTimeOff::class, $record]))
            ->schema(fn (Staff $record): array => [
                LeaveKindField::make(),
                Grid::make(2)->schema([
                    DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('From'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->minDate(self::today()->toDateString())
                        ->default(self::today()->toDateString()),
                    DatePicker::make('ends_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('Until'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->minDate(self::today()->toDateString())
                        ->afterOrEqual('starts_on')
                        ->default(self::today()->toDateString()),
                ]),
                TextInput::make('reason')->label(__('Reason'))->maxLength(200)->placeholder(__('Sick, holiday'))
                    ->helperText(__('Only owners and managers see it.')),
                TextEntry::make('sessions_to_cancel')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->color('warning')
                    ->state(fn (Get $get): string => self::sessionsToCancel($record, $get('starts_on'), $get('ends_on'))),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                try {
                    TrainerTimeOff::add($record, CarbonImmutable::parse((string) $data['starts_on']), CarbonImmutable::parse((string) $data['ends_on']), $data['reason'] ?? null, app(CurrentStaff::class)->get(), CarbonImmutable::now(), LeaveKindField::chosen($data));
                } catch (TrainingRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->week = null;
                Notification::make()->success()->title(__('Time off added for :name.', ['name' => (string) $record->user?->name]))->send();
            });
    }

    private function removeTimeOffAction(): Action
    {
        return Action::make('removeTimeOff')->label(__('Remove time off'))
            ->icon(Heroicon::OutlinedTrash)
            ->modalIcon(Heroicon::OutlinedTrash)
            ->color('gray')
            ->modalDescription(__('The days become working days again. Sessions cancelled for them stay cancelled.'))
            ->visible(fn (Staff $record): bool => $this->timeOffOf($record)->isNotEmpty() && Gate::allows('addFor', [TrainerTimeOff::class, $record]))
            ->schema(fn (Staff $record): array => [
                Select::make('time_off_id')->label(__('Time off'))
                    ->native(false)
                    ->required()
                    ->options(fn (): array => $this->timeOffOf($record)->mapWithKeys(fn (TrainerTimeOff $timeOff): array => [$timeOff->id => self::describeTimeOff($timeOff)])->all()),
            ])
            ->action(function (array $data, Staff $record): void {
                $timeOff = TrainerTimeOff::query()->where('trainer_staff_id', $record->id)->findOrFail((int) $data['time_off_id']);
                Gate::authorize('delete', $timeOff);
                $timeOff->remove();

                $this->week = null;
                Notification::make()->success()->title(__('Time off removed.'))->send();
            });
    }

    /**
     * The trainers the staff member may see: at their branches, or only
     * themselves for a trainer.
     *
     * @return Builder<Staff>
     */
    private function trainers(): Builder
    {
        $staff = app(CurrentStaff::class)->get();
        $branchIds = $staff->limitedToBranchIds();

        return Staff::query()
            ->where('role', StaffRole::Trainer)
            ->when($staff->role === StaffRole::Trainer, fn (Builder $query) => $query->whereKey($staff->id))
            ->when($staff->role !== StaffRole::Trainer && $branchIds !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('works_at_all_branches', true)
                ->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey($branchIds))));
    }

    /**
     * @return Collection<int, TrainerHour>
     */
    private function hoursOf(Staff $trainer): Collection
    {
        return $this->week()['hours']->get($trainer->id) ?? new Collection;
    }

    /**
     * @return Collection<int, TrainerTimeOff>
     */
    private function timeOffOf(Staff $trainer): Collection
    {
        return $this->week()['timeOff']->get($trainer->id) ?? new Collection;
    }

    /**
     * @return array{hours: Collection<int, Collection<int, TrainerHour>>, timeOff: Collection<int, Collection<int, TrainerTimeOff>>}
     */
    private function week(): array
    {
        return $this->week ??= [
            'hours' => TrainerHour::query()->with('branch')->orderBy('weekday')->orderBy('starts_at')->get()->groupBy('trainer_staff_id')->map(fn ($hours): Collection => collect($hours->all())),
            'timeOff' => TrainerTimeOff::query()->fromDay(self::today())->orderBy('starts_on')->get()->groupBy('trainer_staff_id')->map(fn ($timeOff): Collection => collect($timeOff->all())),
        ];
    }

    /**
     * "Mon 07:00–10:00 · Main", one a window, or a note when none are set.
     *
     * @return list<string>
     */
    private function weekOf(Staff $trainer): array
    {
        $hours = $this->hoursOf($trainer);

        if ($hours->isEmpty()) {
            return [__('Whenever the branch is open')];
        }

        return $hours->map(fn (TrainerHour $hour): string => Dates::weekday($hour->weekday).' '.substr($hour->starts_at, 0, 5).'–'.substr($hour->ends_at, 0, 5).' · '.$hour->branch?->name)->values()->all();
    }

    private static function describeTimeOff(TrainerTimeOff $timeOff): string
    {
        $days = $timeOff->starts_on->equalTo($timeOff->ends_on)
            ? Dates::short($timeOff->starts_on)
            : __(':from to :to', ['from' => Dates::short($timeOff->starts_on), 'to' => Dates::short($timeOff->ends_on)]);

        // Why someone is off can be about their health, so only they and who manages them see it.
        return Gate::allows('seeReason', $timeOff)
            ? implode(' · ', array_filter([$days, $timeOff->kind === null ? null : __($timeOff->kind->label()), $timeOff->reason]))
            : $days;
    }

    /**
     * "2 sessions on those days will be cancelled", as the days are chosen.
     */
    private static function sessionsToCancel(Staff $trainer, mixed $startsOn, mixed $endsOn): string
    {
        if (! is_string($startsOn) || ! is_string($endsOn) || $startsOn === '' || $endsOn === '' || $endsOn < $startsOn) {
            return __('Choose the days to see the sessions on them.');
        }

        $count = TrainerTimeOff::sessionsDuring($trainer, CarbonImmutable::parse($startsOn), CarbonImmutable::parse($endsOn))->count();

        return trans_choice('{0} No sessions are booked on those days.|{1} 1 session on those days will be cancelled.|[2,*] :count sessions on those days will be cancelled.', $count);
    }

    /**
     * @return Builder<Branch>
     */
    private static function theirBranches(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? Branch::query() : Branch::query()->whereKey($branchIds);
    }

    private static function isTrainer(): bool
    {
        $currentStaff = app(CurrentStaff::class);

        return $currentStaff->has() && $currentStaff->get()->role === StaffRole::Trainer;
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

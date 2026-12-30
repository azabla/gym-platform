<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Exceptions\ShiftRefused;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Models\StaffTimeOff;
use App\Domains\Shifts\Rota;
use App\Domains\Shifts\Standings\ShiftStanding;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\Forms\LeaveKindField;
use App\Filament\Staff\Support\ShiftTexts;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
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
use Illuminate\Support\Str;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Who works when, a week at a time (ADR 0079): a row a person, a column a
 * day, and how each shift gone by went. Owners and managers set people's
 * weeks, change single days and give time off here; accountants only look.
 * Everyone else has My shifts.
 */
class WeeklyRota extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Rota';

    protected static ?string $slug = 'rota';

    protected ?string $subheading = 'Who works when. Set each person\'s week once and their shifts are made four weeks ahead; change a single day when it differs.';

    /** Any day of the week shown; this week when empty. */
    #[Url(as: 'week')]
    public ?string $week = null;

    /**
     * The week's shifts, how each stands and who is off then or later, looked
     * up once for the page.
     *
     * @var array{shifts: Collection<int, Collection<int, Shift>>, standings: array<int, ShiftStanding>, timeOff: Collection<int, Collection<int, StaffTimeOff>>, daysOff: array<int, list<string>>}|null
     */
    private ?array $shown = null;

    /**
     * What the staff member may do for each person, asked once for the page.
     *
     * @var array<string, bool>
     */
    private array $may = [];

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', Shift::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('previousWeek')->label(__('Previous week'))
                ->icon(Heroicon::OutlinedChevronLeft)
                ->color('gray')
                ->action(fn () => $this->show($this->monday()->subWeek())),
            Action::make('thisWeek')->label(__('This week'))
                ->color('gray')
                ->disabled(fn (): bool => $this->monday()->toDateString() === self::today()->startOfWeek()->toDateString())
                ->action(fn () => $this->show(self::today())),
            Action::make('nextWeek')->label(__('Next week'))
                ->icon(Heroicon::OutlinedChevronRight)
                ->iconPosition('after')
                ->color('gray')
                ->disabled(fn (): bool => $this->monday()->addWeek()->toDateString() > self::lastDay()->toDateString())
                ->action(fn () => $this->show($this->monday()->addWeek())),
        ];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedCalendarDays, __('Nobody to show'), __('Staff at your branches show here, with the shifts of the week.'))
            ->query(fn (): Builder => $this->people())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'branches']))
            ->paginated(false)
            ->description(fn (): string => __(':from to :to', ['from' => Dates::short($this->monday()), 'to' => Dates::short($this->monday()->addDays(6))]))
            ->columns([
                TextColumn::make('user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Staff $record): string => Badges::label($record->role)),
                ...array_map($this->dayColumn(...), range(0, 6)),
                TextColumn::make('total')->label(__('In the week'))
                    ->state(fn (Staff $record): string => ShiftTexts::duration($this->minutesOf($record)))
                    ->alignEnd(),
            ])
            ->filters([
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => self::theirBranches()->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): void {
                        /** @var Builder<Staff> $query */
                        $query->atAnyOfBranches(filled($data['value'] ?? null) ? [(int) $data['value']] : null);
                    }),
                SelectFilter::make('role')->label(__('Role'))
                    ->native(false)
                    ->options(collect(StaffRole::cases())->mapWithKeys(fn (StaffRole $role): array => [$role->value => Badges::label($role)])->all()),
            ])
            ->recordActions([
                $this->changeDayAction(),
                ActionGroup::make([
                    $this->setWeekAction(),
                    Action::make('trainerHours')->label(__('Trainer hours'))
                        ->icon(Heroicon::OutlinedClock)
                        ->visible(fn (Staff $record): bool => $record->role === StaffRole::Trainer && $this->may('manage', $record))
                        ->url(TrainerHours::getUrl()),
                    $this->addTimeOffAction(),
                    $this->removeTimeOffAction(),
                    $this->takeOffAction(),
                    $this->undoAction(),
                ]),
            ]);
    }

    /**
     * One day of the week: the person's shifts, coloured by how they went.
     */
    private function dayColumn(int $offset): TextColumn
    {
        return TextColumn::make("day_{$offset}")
            ->label(fn (): string => Dates::dayOfWeek($this->monday()->addDays($offset)))
            ->state(fn (Staff $record): array => array_map(strval(...), array_keys($this->linesOf($record, $offset))))
            ->listWithLineBreaks()
            ->badge()
            ->color(fn (string $state, Staff $record): string => $this->linesOf($record, $offset)[$state] ?? 'gray')
            ->tooltip(fn (Staff $record): ?string => $this->changesOf($record, $offset))
            ->placeholder('–');
    }

    private function setWeekAction(): Action
    {
        return Action::make('setWeek')->label(__('Set week'))
            ->icon(Heroicon::OutlinedCalendarDays)
            ->modalIcon(Heroicon::OutlinedCalendarDays)
            ->modalWidth(Width::FourExtraLarge)
            ->modalHeading(fn (Staff $record): string => __('The week of :name', ['name' => (string) $record->user?->name]))
            ->modalDescription(__('The hours they usually work. Shifts are made from them four weeks ahead; days changed by hand stay as they are.'))
            ->visible(fn (Staff $record): bool => $record->role !== StaffRole::Trainer && $this->may('manage', $record))
            ->fillForm(fn (Staff $record): array => ['hours' => self::groupedWeekOf($record)])
            ->schema(fn (Staff $record): array => [
                Repeater::make('hours')
                    ->hiddenLabel()
                    ->addActionLabel(__('Add hours'))
                    ->live()
                    ->columns(3)
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->schema([
                        ToggleButtons::make('weekdays')->label(__('Weekdays'))
                            ->multiple()
                            ->inline()
                            ->required()
                            ->columnSpanFull()
                            ->options(collect(range(1, 7))->mapWithKeys(fn (int $weekday): array => [$weekday => Dates::weekday($weekday)])->all()),
                        ...self::hoursFields($record),
                    ]),
                TextEntry::make('total')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedClock)
                    ->state(fn (Get $get): string => __(':time a week', ['time' => ShiftTexts::duration(self::minutesIn((array) $get('hours')))])),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                $week = [];

                foreach ((array) ($data['hours'] ?? []) as $hours) {
                    foreach ((array) $hours['weekdays'] as $weekday) {
                        $week[] = ['weekday' => (int) $weekday, ...self::windowOf($hours)];
                    }
                }

                try {
                    StaffHour::setFor($record, $week, app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (ShiftRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->saved(__('Week saved for :name.', ['name' => (string) $record->user?->name]));
            });
    }

    private function changeDayAction(): Action
    {
        return Action::make('changeDay')->label(__('Change a day'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalHeading(fn (Staff $record): string => __('Change a day of :name', ['name' => (string) $record->user?->name]))
            ->modalDescription(__('What they work on that day alone. Remove the hours if they don\'t work. They are told.'))
            ->visible(fn (Staff $record): bool => $record->role !== StaffRole::Trainer && $this->may('manage', $record) && $this->monday()->addDays(6)->toDateString() >= self::today()->toDateString())
            ->fillForm(function (Staff $record): array {
                $day = $this->monday()->max(self::today())->toDateString();

                return ['day' => $day, 'shifts' => self::hoursToComeOn($record, $day)];
            })
            ->schema(fn (Staff $record): array => [
                DatePicker::make('day')->hint(Dates::otherCalendarHint())
                    ->label(__('Day'))
                    ->required()
                    ->native(false)
                    ->displayFormat('D j M Y')
                    ->minDate(self::today()->toDateString())
                    ->maxDate(self::lastDay()->toDateString())
                    ->live()
                    ->afterStateUpdated(fn (mixed $state, Set $set) => $set('shifts', self::hoursToComeOn($record, $state))),
                TextEntry::make('started')
                    ->hiddenLabel()
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->visible(fn (Get $get): bool => self::startedOn($record, $get('day')) !== [])
                    ->state(fn (Get $get): string => __('Already started, so it stays: :shifts.', ['shifts' => implode(', ', self::startedOn($record, $get('day')))])),
                Repeater::make('shifts')->label(__('Shifts'))
                    ->addActionLabel(__('Add hours'))
                    ->columns(3)
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->schema(self::hoursFields($record)),
                TextInput::make('note')->label(__('Note'))->maxLength(200)->placeholder(__('Covering for Selam')),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                try {
                    Shift::setDay(
                        $record,
                        CarbonImmutable::parse((string) $data['day']),
                        array_values(array_map(self::windowOf(...), (array) ($data['shifts'] ?? []))),
                        $data['note'] ?? null,
                        app(CurrentStaff::class)->get(),
                        CarbonImmutable::now(),
                    );
                } catch (ShiftRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->week = (string) $data['day'];
                $this->saved(__(':day saved for :name.', ['day' => Dates::dayOfWeek((string) $data['day']), 'name' => (string) $record->user?->name]));
            });
    }

    private function addTimeOffAction(): Action
    {
        return Action::make('addTimeOff')->label(__('Add time off'))
            ->icon(Heroicon::OutlinedSun)
            ->modalIcon(Heroicon::OutlinedSun)
            ->modalWidth(Width::Large)
            ->modalDescription(fn (Staff $record): string => __('Days :name doesn\'t work. Their shifts on them are taken off the rota, and one they missed no longer counts as missed.', ['name' => (string) $record->user?->name]))
            ->visible(fn (Staff $record): bool => $record->role !== StaffRole::Trainer && $this->may('manage', $record))
            ->schema(fn (Staff $record): array => [
                LeaveKindField::make(),
                Grid::make(2)->schema([
                    DatePicker::make('starts_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('From'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->minDate($this->firstDayOff($record)->toDateString())
                        ->default(self::today()->toDateString()),
                    DatePicker::make('ends_on')->hint(Dates::otherCalendarHint())->live()
                        ->label(__('Until'))
                        ->required()
                        ->native(false)
                        ->displayFormat('j M Y')
                        ->afterOrEqual('starts_on')
                        ->default(self::today()->toDateString()),
                ]),
                TextInput::make('reason')->label(__('Reason'))->maxLength(200)->placeholder(__('Sick, holiday'))
                    ->helperText(__('Only owners and managers see it.')),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                try {
                    StaffTimeOff::add($record, CarbonImmutable::parse((string) $data['starts_on']), CarbonImmutable::parse((string) $data['ends_on']), $data['reason'] ?? null, app(CurrentStaff::class)->get(), CarbonImmutable::now(), LeaveKindField::chosen($data));
                } catch (ShiftRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->saved(__('Time off added for :name.', ['name' => (string) $record->user?->name]));
            });
    }

    private function removeTimeOffAction(): Action
    {
        return Action::make('removeTimeOff')->label(__('Remove time off'))
            ->icon(Heroicon::OutlinedTrash)
            ->modalIcon(Heroicon::OutlinedTrash)
            ->modalWidth(Width::Large)
            ->modalDescription(__('They work on those days again, as their week says.'))
            ->visible(fn (Staff $record): bool => $this->may('manage', $record) && $this->timeOffOf($record)->isNotEmpty())
            ->schema(fn (Staff $record): array => [
                Select::make('time_off_id')->label(__('Time off'))
                    ->native(false)
                    ->required()
                    ->options(fn (): array => $this->timeOffOf($record)->mapWithKeys(fn (StaffTimeOff $timeOff): array => [$timeOff->id => self::describeTimeOff($timeOff)])->all()),
            ])
            ->action(function (array $data, Staff $record): void {
                $this->timeOffOf($record)->firstOrFail(fn (StaffTimeOff $timeOff): bool => $timeOff->id === (int) $data['time_off_id'])->remove(app(CurrentStaff::class)->get(), CarbonImmutable::now());

                $this->saved(__('Time off removed.'));
            });
    }

    private function takeOffAction(): Action
    {
        return Action::make('takeOff')->label(__('Take a shift off the rota'))
            ->icon(Heroicon::OutlinedMinusCircle)
            ->modalIcon(Heroicon::OutlinedMinusCircle)
            ->modalWidth(Width::Large)
            ->modalDescription(__('For one that has started, when they weren\'t needed after all: it no longer counts as missed or late.'))
            ->visible(fn (Staff $record): bool => $this->startedOf($record)->isNotEmpty() && $this->may('correct', $record))
            ->schema(fn (Staff $record): array => [
                Select::make('shift_id')->label(__('Shift'))
                    ->native(false)
                    ->required()
                    ->options(fn (): array => $this->startedOf($record)->mapWithKeys(fn (Shift $shift): array => [$shift->id => self::describe($shift)])->all()),
                TextInput::make('note')->label(__('Note'))->maxLength(200)->placeholder(__('The branch had no power')),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                try {
                    Shift::query()->where('staff_id', $record->id)->findOrFail((int) $data['shift_id'])
                        ->takeOff($data['note'] ?? null, app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (ShiftRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->saved(__('Shift taken off the rota.'));
            });
    }

    private function undoAction(): Action
    {
        return Action::make('undo')->label(__('Undo a change'))
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalWidth(Width::Large)
            ->modalDescription(__('A day to come follows their week again, and a shift taken off the rota is put back.'))
            ->visible(fn (Staff $record): bool => $this->may('manage', $record) && $this->changesToUndo($record) !== [])
            ->schema(fn (Staff $record): array => [
                Select::make('shift_id')->label(__('What to undo'))
                    ->native(false)
                    ->required()
                    ->options(fn (): array => $this->changesToUndo($record)),
            ])
            ->action(function (array $data, Staff $record, Action $action): void {
                try {
                    Shift::query()->where('staff_id', $record->id)->findOrFail((int) $data['shift_id'])
                        ->undoChange(app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (ShiftRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->saved(__('Change undone.'));
            });
    }

    /**
     * @return list<Select|TimePicker>
     */
    private static function hoursFields(Staff $staff): array
    {
        $branches = $staff->branchesWorkedAt()->pluck('name', 'id')->all();

        return [
            Select::make('branch_id')->label(__('Branch'))
                ->native(false)
                ->required()
                ->default(count($branches) === 1 ? array_key_first($branches) : null)
                ->options($branches),
            TimePicker::make('starts_at')->label(__('Starts at'))->seconds(false)->required()->prefixIcon(Heroicon::OutlinedSun),
            TimePicker::make('ends_at')->label(__('Ends at'))->seconds(false)->required()->prefixIcon(Heroicon::OutlinedMoon)
                ->helperText(__('Earlier than the start means the next morning.')),
        ];
    }

    /**
     * @param  array<string, mixed>  $hours
     * @return array{branch_id: int, starts_at: string, ends_at: string}
     */
    private static function windowOf(array $hours): array
    {
        return [
            'branch_id' => (int) $hours['branch_id'],
            'starts_at' => substr((string) $hours['starts_at'], 0, 5),
            'ends_at' => substr((string) $hours['ends_at'], 0, 5),
        ];
    }

    /**
     * The person's week as the form shows it: weekdays with the same hours at
     * the same branch together.
     *
     * @return array<string, array{weekdays: list<int>, branch_id: int, starts_at: string, ends_at: string}>
     */
    private static function groupedWeekOf(Staff $staff): array
    {
        return collect(StaffHour::weekOf($staff))
            ->groupBy(fn (array $hour): string => "{$hour['branch_id']}|{$hour['starts_at']}|{$hour['ends_at']}")
            ->mapWithKeys(fn (Collection $hours): array => [(string) Str::uuid() => [
                'weekdays' => array_values(array_map(intval(...), $hours->pluck('weekday')->all())),
                ...self::windowOf($hours->first() ?? []),
            ]])
            ->all();
    }

    /**
     * How many minutes a week the hours typed so far come to.
     *
     * @param  array<int|string, mixed>  $hours
     */
    private static function minutesIn(array $hours): int
    {
        $minutes = 0;

        foreach ($hours as $one) {
            if (! is_array($one) || blank($one['starts_at'] ?? null) || blank($one['ends_at'] ?? null)) {
                continue;
            }

            [$startsAt, $endsAt] = Rota::moments(self::today(), substr((string) $one['starts_at'], 0, 5), substr((string) $one['ends_at'], 0, 5), 'UTC');
            $minutes += count((array) ($one['weekdays'] ?? [])) * (int) $startsAt->diffInMinutes($endsAt);
        }

        return $minutes;
    }

    /**
     * The person's shifts still to come on the day, as the form shows them.
     *
     * @return array<string, array{branch_id: int, starts_at: string, ends_at: string}>
     */
    private static function hoursToComeOn(Staff $staff, mixed $day): array
    {
        if (! is_string($day) || $day === '') {
            return [];
        }

        return Shift::toComeOn($staff, CarbonImmutable::parse($day), CarbonImmutable::now())
            ->mapWithKeys(fn (Shift $shift): array => [(string) Str::uuid() => [
                'branch_id' => $shift->branch_id,
                'starts_at' => $shift->starts_at->setTimezone(self::timezone())->format('H:i'),
                'ends_at' => $shift->ends_at->setTimezone(self::timezone())->format('H:i'),
            ]])
            ->all();
    }

    /**
     * @return list<string>
     */
    private static function startedOn(Staff $staff, mixed $day): array
    {
        if (! is_string($day) || $day === '') {
            return [];
        }

        $day = CarbonImmutable::parse($day);

        return array_values(Shift::query()->where('staff_id', $staff->id)->onTheRota()->onDays($day, $day)->where('starts_at', '<=', CarbonImmutable::now()->utc())->orderBy('starts_at')->get()
            ->map(fn (Shift $shift): string => ShiftTexts::hours($shift, self::timezone()))->all());
    }

    /**
     * The staff at the staff member's branches, by name.
     *
     * @return Builder<Staff>
     */
    private function people(): Builder
    {
        return Staff::query()
            ->atAnyOfBranches(app(CurrentStaff::class)->get()->limitedToBranchIds())
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id'));
    }

    /**
     * @return array{shifts: Collection<int, Collection<int, Shift>>, standings: array<int, ShiftStanding>, timeOff: Collection<int, Collection<int, StaffTimeOff>>, daysOff: array<int, list<string>>}
     */
    private function shown(): array
    {
        if ($this->shown !== null) {
            return $this->shown;
        }

        [$monday, $sunday] = [$this->monday(), $this->monday()->addDays(6)];
        $shifts = Shift::query()
            ->with(['branch', 'changedBy.user', 'swappedWith.user'])
            ->onDays($monday, $sunday)
            ->whereIn('branch_id', $this->branchIdsShown())
            ->orderBy('starts_at')
            ->get()
            ->toBase();
        $allTimeOff = StaffTimeOff::query()->where('ends_on', '>=', $monday->toDateString())->orderBy('starts_on')->get()->toBase();
        $daysOff = [];

        foreach ($allTimeOff->filter(fn (StaffTimeOff $timeOff): bool => $timeOff->starts_on->lessThanOrEqualTo($sunday)) as $timeOff) {
            $daysOff[(int) $timeOff->staff_id] = [...$daysOff[(int) $timeOff->staff_id] ?? [], ...self::daysBetween($timeOff->starts_on->max($monday), $timeOff->ends_on->min($sunday))];
        }

        foreach (TrainerTimeOff::query()->where('starts_on', '<=', $sunday->toDateString())->where('ends_on', '>=', $monday->toDateString())->get() as $timeOff) {
            $daysOff[(int) $timeOff->trainer_staff_id] = [...$daysOff[(int) $timeOff->trainer_staff_id] ?? [], ...self::daysBetween($timeOff->starts_on->max($monday), $timeOff->ends_on->min($sunday))];
        }

        return $this->shown = [
            'shifts' => $shifts->groupBy('staff_id'),
            'standings' => ShiftStandings::of(app(CurrentOrganization::class)->get(), $shifts, CarbonImmutable::now()),
            'timeOff' => $allTimeOff->groupBy('staff_id'),
            'daysOff' => $daysOff,
        ];
    }

    /**
     * The person's shifts on the day of the week shown, the ones taken off
     * the rota included.
     *
     * @return Collection<int, Shift>
     */
    private function shiftsOf(Staff $staff, ?int $offset = null): Collection
    {
        $day = $offset === null ? null : $this->monday()->addDays($offset)->toDateString();

        return ($this->shown()['shifts']->get($staff->id) ?? new Collection)
            ->filter(fn (Shift $shift): bool => $day === null || $shift->day->toDateString() === $day)
            ->values();
    }

    /**
     * What a day's cell says, line by line, each with its colour.
     *
     * @return array<string, string>
     */
    private function linesOf(Staff $staff, int $offset): array
    {
        $lines = [];

        if (in_array($this->monday()->addDays($offset)->toDateString(), $this->shown()['daysOff'][$staff->id] ?? [], true)) {
            $lines[__('Time off')] = 'gray';
        }

        foreach ($this->shiftsOf($staff, $offset) as $shift) {
            if ($shift->taken_off_at !== null) {
                continue;
            }

            $standing = $this->shown()['standings'][$shift->id];
            $parts = [
                ShiftTexts::hours($shift, self::timezone()),
                count($this->branchIdsShown()) > 1 ? $shift->branch?->name : null,
                ShiftTexts::standing($standing),
            ];
            $lines[implode(' · ', array_filter($parts))] = ShiftTexts::color($standing);
        }

        return $lines;
    }

    /**
     * Who changed the day by hand, and why.
     */
    private function changesOf(Staff $staff, int $offset): ?string
    {
        $changes = $this->shiftsOf($staff, $offset)
            ->filter(fn (Shift $shift): bool => $shift->changed_at !== null)
            ->map(fn (Shift $shift): string => ($shift->swapped_with_staff_id === null
                ? __('Changed by :name', ['name' => (string) $shift->changedBy?->user?->name])
                : __('Swapped with :name, approved by :by', ['name' => (string) $shift->swappedWith?->user?->name, 'by' => (string) $shift->changedBy?->user?->name])).($shift->note === null ? '' : ": {$shift->note}"))
            ->unique();

        return $changes->isEmpty() ? null : $changes->implode("\n");
    }

    private function minutesOf(Staff $staff): int
    {
        return (int) $this->shiftsOf($staff)
            ->filter(fn (Shift $shift): bool => $shift->taken_off_at === null)
            ->sum(fn (Shift $shift): int => $shift->minutes());
    }

    /**
     * The person's shifts of the week shown that have started and are still
     * on the rota.
     *
     * @return Collection<int, Shift>
     */
    private function startedOf(Staff $staff): Collection
    {
        return $this->shiftsOf($staff)->filter(fn (Shift $shift): bool => $shift->taken_off_at === null && $shift->hasStarted(CarbonImmutable::now()))->values();
    }

    /**
     * What can be undone in the week shown, by shift: once for each day to
     * come changed by hand, and each shift taken off the rota since it
     * started.
     *
     * @return array<int, string>
     */
    private function changesToUndo(Staff $staff): array
    {
        $now = CarbonImmutable::now();
        $changed = $this->shiftsOf($staff)->filter(fn (Shift $shift): bool => $shift->changed_at !== null);
        $toCome = $changed->reject(fn (Shift $shift): bool => $shift->hasStarted($now))->unique(fn (Shift $shift): string => $shift->day->toDateString())
            ->mapWithKeys(fn (Shift $shift): array => [$shift->id => Dates::dayOfWeek($shift->day)]);
        $takenOff = $changed->filter(fn (Shift $shift): bool => $shift->hasStarted($now) && $shift->taken_off_at !== null && $this->may('correct', $staff))
            ->mapWithKeys(fn (Shift $shift): array => [$shift->id => self::describe($shift)]);

        return $toCome->union($takenOff)->all();
    }

    /**
     * The person's time off from the week shown on, that the staff member may
     * remove.
     *
     * @return Collection<int, StaffTimeOff>
     */
    private function timeOffOf(Staff $staff): Collection
    {
        return ($this->shown()['timeOff']->get($staff->id) ?? new Collection)
            ->filter(fn (StaffTimeOff $timeOff): bool => $timeOff->starts_on->toDateString() >= $this->firstDayOff($staff)->toDateString())
            ->values();
    }

    /**
     * How far back time off can be recorded for the person by the staff
     * member.
     */
    private function firstDayOff(Staff $staff): CarbonImmutable
    {
        return $this->may('correct', $staff) ? self::today()->subDays(StaffTimeOff::DAYS_BACK) : self::today();
    }

    private static function describe(Shift $shift): string
    {
        return Dates::dayOfWeek($shift->day).' '.ShiftTexts::hours($shift, self::timezone()).' · '.$shift->branch?->name;
    }

    private static function describeTimeOff(StaffTimeOff $timeOff): string
    {
        $days = $timeOff->starts_on->equalTo($timeOff->ends_on)
            ? Dates::short($timeOff->starts_on)
            : __(':from to :to', ['from' => Dates::short($timeOff->starts_on), 'to' => Dates::short($timeOff->ends_on)]);

        return implode(' · ', array_filter([$days, $timeOff->kind === null ? null : __($timeOff->kind->label()), $timeOff->reason]));
    }

    /**
     * @return list<string>
     */
    private static function daysBetween(CarbonImmutable $firstDay, CarbonImmutable $lastDay): array
    {
        $days = [];

        for ($day = $firstDay; $day->lessThanOrEqualTo($lastDay); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        return $days;
    }

    /**
     * The branches whose shifts are shown: the one chosen, or all of theirs.
     *
     * @return list<int>
     */
    private function branchIdsShown(): array
    {
        $chosen = $this->tableFilters['branch']['value'] ?? null;
        $theirs = array_values(array_map(intval(...), self::theirBranches()->modelKeys()));

        return is_numeric($chosen) ? array_values(array_intersect($theirs, [(int) $chosen])) : $theirs;
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Branch>
     */
    private static function theirBranches(): \Illuminate\Database\Eloquent\Collection
    {
        return once(fn (): \Illuminate\Database\Eloquent\Collection => app(CurrentStaff::class)->get()->branchesWorkedAt());
    }

    private function may(string $ability, Staff $staff): bool
    {
        return $this->may["{$ability}-{$staff->id}"] ??= Gate::allows($ability, [Shift::class, $staff]);
    }

    private function saved(string $title): void
    {
        $this->shown = null;
        Notification::make()->success()->title($title)->send();
    }

    private function show(CarbonImmutable $day): void
    {
        $this->week = $day->toDateString();
        $this->shown = null;
    }

    private function monday(): CarbonImmutable
    {
        $day = is_string($this->week) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->week) === 1 ? CarbonImmutable::parse($this->week) : self::today();

        return CarbonImmutable::parse($day->toDateString())->startOfWeek(CarbonImmutable::MONDAY);
    }

    private static function lastDay(): CarbonImmutable
    {
        return Rota::lastDay(app(CurrentOrganization::class)->get());
    }

    private static function timezone(): string
    {
        return app(CurrentOrganization::class)->get()->timezone;
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

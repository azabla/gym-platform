<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Exceptions\ClockInRefused;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInChange;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Rota;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use App\Filament\Staff\Support\ShiftTexts;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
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
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * When everyone came and went (ADR 0079), the latest first: which shift it
 * was for, clock-outs forgotten and to be checked, and times recorded or
 * corrected by hand, with what they were before. Owners and managers correct
 * them here; accountants look.
 */
class ClockIns extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedFingerPrint;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Clock-ins';

    protected static ?string $slug = 'clock-ins';

    protected ?string $subheading = 'When everyone came and went. Check the ones closed for staff who forgot to clock out, and correct a time when it is wrong.';

    /**
     * The shift each clock-in on the page was for, looked up once.
     *
     * @var array<int, Shift|null>|null
     */
    private ?array $shifts = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', ClockIn::class);
    }

    public static function getNavigationBadge(): ?string
    {
        if (! self::canAccess()) {
            return null;
        }

        $toCheck = self::atTheirBranches()->counted()->whereNotNull('closed_for_them_at')->count();

        return $toCheck === 0 ? null : (string) $toCheck;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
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
            $this->recordAction(),
        ];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedFingerPrint, __('No clock-ins yet'), __('Staff clock in with the code on the Door screen, once an owner or manager shows it there.'))
            ->query(fn (): Builder => self::atTheirBranches())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['staff.user', 'branch', 'recordedBy.user'])->withCount('changes'))
            ->defaultSort('clocked_in_at', 'desc')
            ->columns([
                TextColumn::make('staff.user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (ClockIn $record): string => $record->staff === null ? '' : Badges::label($record->staff->role)),
                TextColumn::make('clocked_in_at')->label(__('Came at'))
                    ->formatStateUsing(fn (ClockIn $record): string => Dates::dayOfWeek(self::local($record->clocked_in_at)).', '.self::local($record->clocked_in_at)->format('H:i'))
                    ->sortable(),
                TextColumn::make('clocked_out_at')->label(__('Went at'))
                    ->formatStateUsing(fn (ClockIn $record): string => self::timeWent($record))
                    ->placeholder(__('Still in')),
                TextColumn::make('time_in')->label(__('Time in'))
                    ->state(fn (ClockIn $record): ?string => $record->clocked_out_at === null ? null : ShiftTexts::duration($record->minutes()))
                    ->placeholder('–'),
                TextColumn::make('shift')->label(__('Shift'))
                    ->state(fn (ClockIn $record): ?string => $this->shiftOf($record) === null ? null : ShiftTexts::hours($this->shiftOf($record), self::timezone()))
                    ->placeholder(__('Extra')),
                TextColumn::make('branch.name')->label(__('Branch')),
                TextColumn::make('marks')->label(__('Status'))
                    ->badge()
                    ->state(fn (ClockIn $record): array => array_keys(self::marksOf($record)))
                    ->color(fn (string $state, ClockIn $record): string => self::marksOf($record)[$state] ?? 'gray')
                    ->placeholder('–'),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->placeholder(__('All but removed'))
                    ->options([
                        'to_check' => __('To check'),
                        'in' => __('Still in'),
                        'by_hand' => __('Recorded or corrected by hand'),
                        'removed' => __('Removed'),
                    ])
                    ->query(function (Builder $query, array $data): void {
                        /** @var Builder<ClockIn> $query */
                        match ($data['value'] ?? null) {
                            'to_check' => $query->counted()->whereNotNull('closed_for_them_at'),
                            'in' => $query->counted()->whereNull('clocked_out_at'),
                            'by_hand' => $query->counted()->whereHas('changes'),
                            'removed' => $query->whereNotNull('removed_at'),
                            default => $query->counted(),
                        };
                    }),
                SelectFilter::make('staff_id')->label(__('Staff member'))
                    ->native(false)
                    ->searchable()
                    ->options(fn (): array => self::people()),
                SelectFilter::make('branch_id')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all()),
                Tables::dateRange('clocked_in_at', 'clocked_in_at', __('Day'), isMoment: true),
            ])
            ->recordActions([
                $this->correctAction(),
                $this->removeAction(),
                $this->changesAction(),
            ]);
    }

    private function recordAction(): Action
    {
        return Action::make('record')->label(__('Record a time'))
            ->icon(Heroicon::OutlinedPlus)
            ->modalIcon(Heroicon::OutlinedClock)
            ->modalWidth(Width::Large)
            ->modalDescription(__('For someone who couldn\'t clock in themselves. It shows as recorded by you, with the reason.'))
            ->visible(fn (): bool => Gate::allows('create', ClockIn::class))
            ->schema([
                Select::make('staff_id')->label(__('Staff member'))
                    ->native(false)
                    ->searchable()
                    ->required()
                    ->live()
                    ->options(fn (): array => self::people(mayBeCorrected: true)),
                Select::make('branch_id')->label(__('Branch'))
                    ->native(false)
                    ->required()
                    ->options(fn (Get $get): array => app(CurrentStaff::class)->get()->branchesWorkedAt()
                        ->filter(fn (Branch $branch): bool => Staff::query()->find($get('staff_id'))?->worksAt($branch) ?? true)
                        ->pluck('name', 'id')->all()),
                ...self::timeFields(),
            ])
            ->action(function (array $data, Action $action): void {
                $person = Staff::query()->findOrFail((int) $data['staff_id']);
                Gate::authorize('correct', [Shift::class, $person]);

                try {
                    [$inAt, $outAt] = self::momentsIn($data);
                    ClockIn::record($person, app(CurrentStaff::class)->get()->branchesWorkedAt()->findOrFail((int) $data['branch_id']), $inAt, $outAt, (string) $data['reason'], app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (ClockInRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->saved(__('Time recorded for :name.', ['name' => (string) $person->user?->name]));
            });
    }

    private function correctAction(): Action
    {
        return Action::make('correct')->label(__('Correct'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalIcon(Heroicon::OutlinedPencilSquare)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (ClockIn $record): string => __('Correct the time of :name', ['name' => (string) $record->staff?->user?->name]))
            ->modalDescription(__('The times before are kept, with your name and the reason.'))
            ->visible(fn (ClockIn $record): bool => $record->removed_at === null && Gate::allows('correct', $record))
            ->fillForm(fn (ClockIn $record): array => [
                'day' => self::local($record->clocked_in_at)->toDateString(),
                'from' => self::local($record->clocked_in_at)->format('H:i'),
                // One closed without hours has no time to start from.
                'until' => $record->clocked_out_at === null || $record->minutes() === 0 ? null : self::local($record->clocked_out_at)->format('H:i'),
            ])
            ->schema(self::timeFields())
            ->action(function (array $data, ClockIn $record, Action $action): void {
                try {
                    [$inAt, $outAt] = self::momentsIn($data);
                    // The seconds they clocked in at are kept when that time stays.
                    $inAt = $inAt->equalTo($record->clocked_in_at->startOfMinute()) ? $record->clocked_in_at : $inAt;
                    $record->correct($inAt, $outAt, (string) $data['reason'], app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (ClockInRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->saved(__('Time corrected.'));
            });
    }

    private function removeAction(): Action
    {
        return Action::make('remove')->label(__('Remove'))
            ->icon(Heroicon::OutlinedTrash)
            ->modalIcon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->modalWidth(Width::Large)
            ->modalDescription(__('For one made by mistake. It counts nowhere, and stays under the Removed filter.'))
            ->visible(fn (ClockIn $record): bool => $record->removed_at === null && Gate::allows('correct', $record))
            ->schema([self::reasonField()])
            ->action(function (array $data, ClockIn $record, Action $action): void {
                try {
                    $record->remove((string) $data['reason'], app(CurrentStaff::class)->get(), CarbonImmutable::now());
                } catch (ClockInRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                $this->saved(__('Clock-in removed.'));
            });
    }

    private function changesAction(): Action
    {
        return Action::make('changes')->label(__('What changed'))
            ->icon(Heroicon::OutlinedDocumentMagnifyingGlass)
            ->modalIcon(Heroicon::OutlinedDocumentMagnifyingGlass)
            ->color('gray')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitAction(false)
            ->modalCancelActionLabel(__('Close'))
            ->visible(fn (ClockIn $record): bool => (int) $record->getAttribute('changes_count') > 0)
            ->schema(fn (ClockIn $record): array => $record->changes()->with('changedBy.user')->orderBy('id')->get()
                ->map(fn (ClockInChange $change): TextEntry => TextEntry::make("change_{$change->id}")
                    ->label(__(':name, :when', ['name' => (string) $change->changedBy?->user?->name, 'when' => Dates::asDateTime(self::timezone())($change->created_at)]))
                    ->state(self::describe($change).' '.$change->reason))
                ->all());
    }

    /**
     * @return list<Component|Field>
     */
    private static function timeFields(): array
    {
        return [
            DatePicker::make('day')->hint(Dates::otherCalendarHint())->live()
                ->label(__('Day they came'))
                ->required()
                ->native(false)
                ->displayFormat('D j M Y')
                ->maxDate(self::today()->toDateString())
                ->minDate(self::today()->subDays(ClockIn::DAYS_BACK)->toDateString())
                ->default(self::today()->toDateString()),
            Grid::make(2)->schema([
                TimePicker::make('from')->label(__('Came at'))->seconds(false)->required()->prefixIcon(Heroicon::OutlinedArrowRightEndOnRectangle),
                TimePicker::make('until')->label(__('Went at'))->seconds(false)->prefixIcon(Heroicon::OutlinedArrowLeftStartOnRectangle)
                    ->helperText(__('Leave it empty if they are still in. Earlier than when they came means the next morning.')),
            ]),
            self::reasonField(),
        ];
    }

    private static function reasonField(): TextInput
    {
        return TextInput::make('reason')->label(__('Reason'))->required()->maxLength(200)->placeholder(__('Forgot to clock out'));
    }

    /**
     * When they came and went, from the day and times typed.
     *
     * @param  array<string, mixed>  $data
     * @return array{CarbonImmutable, CarbonImmutable|null}
     */
    private static function momentsIn(array $data): array
    {
        $day = CarbonImmutable::parse((string) $data['day']);
        $from = substr((string) $data['from'], 0, 5);
        $until = blank($data['until'] ?? null) ? null : substr((string) $data['until'], 0, 5);
        [$inAt, $outAt] = Rota::moments($day, $from, $until ?? $from, self::timezone());

        // The same time twice is no time at all, not a whole day.
        return [$inAt, match ($until) {
            null => null,
            $from => $inAt,
            default => $outAt,
        }];
    }

    /**
     * "06:20 to 14:00, was 06:00, still in." Or that it was recorded or
     * removed.
     */
    private static function describe(ClockInChange $change): string
    {
        $times = fn (?CarbonImmutable $inAt, ?CarbonImmutable $outAt): string => __(':from to :to', [
            'from' => $inAt === null ? '' : self::local($inAt)->format('H:i'),
            'to' => $outAt === null ? __('still in') : self::local($outAt)->format('H:i'),
        ]);

        return match (true) {
            $change->was_in_at === null => __('Recorded :times.', ['times' => $times($change->in_at, $change->out_at)]),
            $change->in_at === null => __('Removed; it was :times.', ['times' => $times($change->was_in_at, $change->was_out_at)]),
            default => __('Changed :before into :after.', ['before' => $times($change->was_in_at, $change->was_out_at), 'after' => $times($change->in_at, $change->out_at)]),
        };
    }

    /**
     * What to know about it, each with its colour.
     *
     * @return array<string, string>
     */
    private static function marksOf(ClockIn $clockIn): array
    {
        return array_filter([
            __('Removed') => $clockIn->removed_at !== null ? 'gray' : null,
            __('To check') => $clockIn->removed_at === null && $clockIn->isToCheck() ? 'warning' : null,
            __('By hand') => $clockIn->recorded_by_staff_id !== null ? 'info' : null,
            __('Corrected') => (int) $clockIn->getAttribute('changes_count') > ($clockIn->recorded_by_staff_id === null ? 0 : 1) && $clockIn->removed_at === null ? 'info' : null,
        ]);
    }

    /**
     * The time they went, with the day when it was another; nothing for one
     * closed without hours.
     */
    private static function timeWent(ClockIn $clockIn): string
    {
        $wentAt = self::local($clockIn->clocked_out_at ?? $clockIn->clocked_in_at);

        return match (true) {
            $clockIn->isToCheck() && $clockIn->minutes() === 0 => __('Not known'),
            $wentAt->isSameDay(self::local($clockIn->clocked_in_at)) => $wentAt->format('H:i'),
            default => Dates::dayOfWeek($wentAt).', '.$wentAt->format('H:i'),
        };
    }

    private function shiftOf(ClockIn $clockIn): ?Shift
    {
        $this->shifts ??= ShiftStandings::shiftsOf(collect(Tables::pageRecords($this))->filter(fn (mixed $record): bool => $record instanceof ClockIn)->values(), CarbonImmutable::now());

        return $this->shifts[$clockIn->id] ?? null;
    }

    /**
     * The staff at the staff member's branches, by id; or only those whose
     * times they may record.
     *
     * @return array<int, string>
     */
    private static function people(bool $mayBeCorrected = false): array
    {
        return Staff::query()->with(['user', 'branches'])
            ->atAnyOfBranches(app(CurrentStaff::class)->get()->limitedToBranchIds())
            ->get()
            ->filter(fn (Staff $staff): bool => ! $mayBeCorrected || Gate::allows('correct', [Shift::class, $staff]))
            ->sortBy(fn (Staff $staff): string => (string) $staff->user?->name)
            ->mapWithKeys(fn (Staff $staff): array => [(int) $staff->id => (string) $staff->user?->name])
            ->all();
    }

    /**
     * @return Builder<ClockIn>
     */
    private static function atTheirBranches(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return ClockIn::query()->when($branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $branchIds ?? []));
    }

    private function saved(string $title): void
    {
        $this->shifts = null;
        Notification::make()->success()->title($title)->send();
    }

    private static function local(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->setTimezone(self::timezone());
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

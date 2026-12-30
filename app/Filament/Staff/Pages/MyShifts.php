<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Leave\LeaveBalances;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Domains\Shifts\Standings\HoursWorked;
use App\Domains\Shifts\Standings\ShiftStanding;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Domains\Shifts\Standings\StaffHours;
use App\Filament\Staff\Actions\AskForTimeOffAction;
use App\Filament\Staff\Actions\SwapShiftAction;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\ShiftTexts;
use App\Filament\Staff\Support\SwapTexts;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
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
 * A staff member's own shifts (ADR 0079): those to come, four weeks ahead,
 * or the last ones and how they went.
 */
class MyShifts extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    /** How many days back the shifts gone by are shown. */
    private const DAYS_BACK = 62;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserCircle;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'My shifts';

    protected ?string $subheading = 'When and where you work, four weeks ahead. You are told when someone else changes it.';

    /**
     * How the shifts on the page stand, looked up once.
     *
     * @var array<int, ShiftStanding>|null
     */
    private ?array $standings = null;

    /** @var array<int, ShiftSwap>|null */
    private ?array $openSwaps = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewOwn', Shift::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [AskForTimeOffAction::make()];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedCalendarDays, __('No shifts'), __('Your shifts show here once an owner or manager sets your week.'))
            ->query(fn (): Builder => Shift::query()
                ->where('staff_id', app(CurrentStaff::class)->get()->id)
                ->onTheRota())
            ->description(fn (): string => self::thisMonth())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['branch', 'swappedWith.user'])->orderBy('starts_at', $this->isShowingPast() ? 'desc' : 'asc'))
            ->columns([
                TextColumn::make('day')->label(__('Day'))
                    ->weight(FontWeight::SemiBold)
                    ->formatStateUsing(fn (Shift $record): string => Dates::dayOfWeek($record->day)),
                TextColumn::make('hours')->label(__('Shift'))
                    ->state(fn (Shift $record): string => ShiftTexts::hours($record, app(CurrentOrganization::class)->get()->timezone))
                    ->description(fn (Shift $record): string => ShiftTexts::duration($record->minutes())),
                TextColumn::make('branch.name')->label(__('Branch')),
                TextColumn::make('standing')->label(__('How it went'))
                    ->badge()
                    ->state(fn (Shift $record): ?string => ShiftTexts::standing($this->standingOf($record)))
                    ->color(fn (Shift $record): string => ShiftTexts::color($this->standingOf($record)))
                    ->placeholder('–'),
                TextColumn::make('note')->label(__('Note'))
                    ->state(fn (Shift $record): array => $this->notesOf($record))
                    ->listWithLineBreaks()
                    ->placeholder('–')
                    ->wrap(),
            ])
            ->recordActions([
                SwapShiftAction::make()
                    ->after(function (): void {
                        $this->openSwaps = null;
                    })
                    ->visible(fn (Shift $record): bool => ! $record->hasStarted(CarbonImmutable::now()) && ! isset($this->openSwaps()[$record->id]) && Gate::allows('askToSwap', [ShiftSwap::class, $record])),
            ])
            ->filters([
                SelectFilter::make('when')->label(__('When'))
                    ->native(false)
                    ->options(['to_come' => __('To come'), 'past' => __('The last two months')])
                    ->default('to_come')
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $this->isShowingPast()
                        ? $query->where('ends_at', '<=', CarbonImmutable::now()->utc())->where('ends_at', '>', CarbonImmutable::now()->subDays(self::DAYS_BACK)->utc())
                        : $query->where('ends_at', '>', CarbonImmutable::now()->utc())),
            ]);
    }

    /**
     * "Worked in Dec 2026: 42 h 15 min, 2 h extra. Late 1 time."
     */
    private static function thisMonth(): string
    {
        $gym = app(CurrentOrganization::class)->get();
        $staffId = app(CurrentStaff::class)->get()->id;
        $month = $gym->today()->startOfMonth();
        $hours = StaffHours::between($gym, $month, $gym->today(), null, CarbonImmutable::now(), $staffId)[$staffId] ?? new HoursWorked;

        return implode(' ', array_filter([
            __('Worked in :month: :time.', ['month' => Dates::month($month), 'time' => ShiftTexts::duration($hours->workedMinutes)]),
            $hours->extraMinutes > 0 ? __('Extra: :time.', ['time' => ShiftTexts::duration($hours->extraMinutes)]) : null,
            $hours->timesLate > 0 ? trans_choice('{1} Late once.|[2,*] Late :count times.', $hours->timesLate) : null,
            $hours->missed > 0 ? trans_choice('{1} 1 shift missed.|[2,*] :count shifts missed.', $hours->missed) : null,
            __('Annual leave left this leave year: :left of :allowed days.', self::leave()),
        ]));
    }

    /**
     * @return array{left: int, allowed: int}
     */
    private static function leave(): array
    {
        $gym = app(CurrentOrganization::class)->get();
        $balance = LeaveBalances::ofOne($gym, app(CurrentStaff::class)->get(), $gym->today());

        return ['left' => $balance->left(), 'allowed' => $balance->allowed()];
    }

    /**
     * Whose the shift was, the swap it waits in, and what was noted.
     *
     * @return list<string>
     */
    private function notesOf(Shift $shift): array
    {
        $swap = $this->openSwaps()[$shift->id] ?? null;

        return array_values(array_filter([
            $shift->swapped_with_staff_id === null ? null : __('Swapped with :name', ['name' => (string) $shift->swappedWith?->user?->name]),
            $swap === null ? null : SwapTexts::waiting($swap),
            $shift->note,
        ]));
    }

    /**
     * The open swaps their shifts are in, by shift, looked up afresh on each
     * request.
     *
     * @return array<int, ShiftSwap>
     */
    private function openSwaps(): array
    {
        if ($this->openSwaps !== null) {
            return $this->openSwaps;
        }

        $this->openSwaps = [];

        foreach (ShiftSwap::query()->with(['staff.user', 'colleague.user'])->seenBy(app(CurrentStaff::class)->get(), CarbonImmutable::now())->open(CarbonImmutable::now())->get() as $swap) {
            foreach (array_filter([$swap->shift_id, $swap->back_shift_id]) as $shiftId) {
                $this->openSwaps[$shiftId] = $swap;
            }
        }

        return $this->openSwaps;
    }

    private function isShowingPast(): bool
    {
        return ($this->tableFilters['when']['value'] ?? null) === 'past';
    }

    private function standingOf(Shift $shift): ShiftStanding
    {
        $this->standings ??= ShiftStandings::of(
            app(CurrentOrganization::class)->get(),
            collect(Tables::pageRecords($this))->filter(fn (mixed $record): bool => $record instanceof Shift)->values(),
            CarbonImmutable::now(),
        );

        return $this->standings[$shift->id];
    }
}

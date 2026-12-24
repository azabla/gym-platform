<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Standings\HoursWorked;
use App\Domains\Shifts\Standings\StaffHours;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\ShiftTexts;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Reports\Csv;
use App\Reports\HoursReport;
use App\Reports\ReportPeriod;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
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
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * What each person worked in a month (ADR 0079): their shifts, the hours they
 * were in, how much of it was extra, and how often they were late, left early
 * or didn't come. Hours only: pay stays outside.
 */
class Hours extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClock;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 4;

    protected static ?string $title = 'Hours worked';

    protected static ?string $slug = 'hours';

    protected ?string $subheading = 'What each person worked in a month, from their clock-ins: shifts that are over, extra time, and how often they were late or didn\'t come.';

    /**
     * The month's hours, worked out once for the page.
     *
     * @var array{key: string, hours: array<int, HoursWorked>}|null
     */
    private ?array $hours = null;

    public static function canAccess(): bool
    {
        return Gate::allows('viewAny', ClockIn::class);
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
            Action::make('download')->label(__('Download CSV'))
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('export', ClockIn::class))
                ->action(fn (): StreamedResponse => Csv::download(new HoursReport($this->period()))),
        ];
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedClock, __('Nobody to show'), __('Staff at your branches show here, with what they worked in the month.'))
            ->query(fn (): Builder => $this->people())
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['user', 'branches']))
            ->columns([
                TextColumn::make('user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Staff $record): string => $record->trashed() ? __('Archived') : Badges::label($record->role)),
                TextColumn::make('worked')->label(__('Worked'))
                    ->state(fn (Staff $record): string => ShiftTexts::duration($this->hoursOf($record)->workedMinutes))
                    ->weight(FontWeight::Bold)
                    ->alignEnd(),
                TextColumn::make('planned')->label(__('On the rota'))
                    ->state(fn (Staff $record): string => ShiftTexts::duration($this->hoursOf($record)->plannedMinutes))
                    ->description(fn (Staff $record): string => trans_choice('{0} No shifts|{1} 1 shift|[2,*] :count shifts', $this->hoursOf($record)->shifts))
                    ->alignEnd(),
                TextColumn::make('extra')->label(__('Extra'))
                    ->state(fn (Staff $record): ?string => $this->hoursOf($record)->extraMinutes === 0 ? null : ShiftTexts::duration($this->hoursOf($record)->extraMinutes))
                    ->placeholder('–')
                    ->alignEnd(),
                TextColumn::make('late')->label(__('Times late'))
                    ->state(fn (Staff $record): ?int => $this->hoursOf($record)->timesLate ?: null)
                    ->description(fn (Staff $record): ?string => $this->hoursOf($record)->timesLate === 0 ? null : ShiftTexts::duration($this->hoursOf($record)->lateMinutes))
                    ->placeholder('–')
                    ->alignEnd(),
                TextColumn::make('left_early')->label(__('Times left early'))
                    ->state(fn (Staff $record): ?int => $this->hoursOf($record)->timesLeftEarly ?: null)
                    ->description(fn (Staff $record): ?string => $this->hoursOf($record)->timesLeftEarly === 0 ? null : ShiftTexts::duration($this->hoursOf($record)->earlyMinutes))
                    ->placeholder('–')
                    ->alignEnd(),
                TextColumn::make('missed')->label(__('Shifts missed'))
                    ->state(fn (Staff $record): ?int => $this->hoursOf($record)->missed ?: null)
                    ->badge()
                    ->color('danger')
                    ->placeholder('–')
                    ->alignEnd(),
                TextColumn::make('to_check')->label(__('To check'))
                    ->state(fn (Staff $record): ?int => $this->hoursOf($record)->toCheck ?: null)
                    ->badge()
                    ->color('warning')
                    ->placeholder('–')
                    ->url(ClockIns::getUrl(['filters' => ['status' => ['value' => 'to_check']]]))
                    ->alignEnd(),
            ])
            ->filters([
                SelectFilter::make('month')->label(__('Month'))
                    ->native(false)
                    ->options(fn (): array => self::monthOptions())
                    ->default(self::today()->format('Y-m'))
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->query(fn (Builder $query): Builder => $query),
            ]);
    }

    /**
     * The staff at the branches shown, and anyone archived who worked there in
     * the month, by name.
     *
     * @return Builder<Staff>
     */
    private function people(): Builder
    {
        $worked = array_keys($this->hours());

        return Staff::query()->withTrashed()
            ->where(fn (Builder $query) => $query
                ->whereKey($worked)
                ->orWhere(fn (Builder $query) => $query
                    ->whereNull('deleted_at')
                    ->whereIn('id', Staff::query()->atAnyOfBranches($this->period()->branchIds)->select('id'))))
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id'));
    }

    private function hoursOf(Staff $staff): HoursWorked
    {
        return $this->hours()[$staff->id] ?? new HoursWorked;
    }

    /**
     * @return array<int, HoursWorked>
     */
    private function hours(): array
    {
        $period = $this->period();
        $key = $period->describe().'|'.implode(',', $period->branchIds ?? []);

        if ($this->hours === null || $this->hours['key'] !== $key) {
            $this->hours = ['key' => $key, 'hours' => StaffHours::between($period->gym, $period->from, $period->to, $period->branchIds, CarbonImmutable::now())];
        }

        return $this->hours['hours'];
    }

    /**
     * The month chosen, at the branch chosen, if it is one of the staff
     * member's, or all of theirs.
     */
    private function period(): ReportPeriod
    {
        $staff = app(CurrentStaff::class)->get();
        $branch = $this->tableFilters['branch']['value'] ?? null;
        $month = $this->tableFilters['month']['value'] ?? null;
        $start = is_string($month) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? CarbonImmutable::parse("{$month}-01") : self::today()->startOfMonth();

        return new ReportPeriod(
            app(CurrentOrganization::class)->get(),
            $start,
            $start->endOfMonth()->startOfDay(),
            is_numeric($branch) && $staff->worksAtEach([(int) $branch]) ? [(int) $branch] : $staff->limitedToBranchIds(),
        );
    }

    /**
     * This month and the eleven before it, newest first.
     *
     * @return array<string, string>
     */
    private static function monthOptions(): array
    {
        $options = [];
        $month = self::today()->startOfMonth();

        for ($i = 0; $i < 12; $i++) {
            $options[$month->format('Y-m')] = Dates::month($month);
            $month = $month->subMonth();
        }

        return $options;
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

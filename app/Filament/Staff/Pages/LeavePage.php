<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Leave\LeaveBalance;
use App\Domains\Shifts\Leave\LeaveBalances;
use App\Domains\Shifts\Models\LeaveAllowance;
use App\Domains\Shifts\Models\LeaveDay;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsTitle;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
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
 * Everyone's leave in a leave year (ADR 0085): the days they have, took and
 * have left, for owners and for the managers of each person.
 */
class LeavePage extends Page implements HasTable
{
    use InteractsWithTable;
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSun;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Shifts;

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'Leave';

    protected static ?string $slug = 'leave';

    protected ?string $subheading = 'How many days of leave each person has, took and has left. Days already given for later count as taken.';

    /**
     * The balances of the people on the page, looked up once.
     *
     * @var array<int, LeaveBalance>|null
     */
    private ?array $balances = null;

    public static function canAccess(): bool
    {
        return Gate::allows('seeLeave', LeaveDay::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedSun, __('Nobody to show'), __('Staff you manage show here, with their days of leave.'))
            ->query(fn (): Builder => self::people())
            ->description(fn (): string => $this->yearShown())
            ->columns([
                TextColumn::make('user.name')->label(__('Staff member'))
                    ->weight(FontWeight::SemiBold)
                    ->searchable()
                    ->description(fn (Staff $record): string => Badges::label($record->role)),
                TextColumn::make('left')->label(__('Annual days left'))
                    ->state(fn (Staff $record): int => $this->balanceOf($record)->left())
                    ->badge()
                    ->color(fn (int $state): string => match (true) {
                        $state < 0 => 'danger',
                        $state === 0 => 'warning',
                        default => 'success',
                    })
                    ->alignEnd(),
                TextColumn::make('taken')->label(__('Annual days taken'))
                    ->state(fn (Staff $record): int => $this->balanceOf($record)->taken(LeaveKind::Annual))
                    ->alignEnd(),
                TextColumn::make('allowed')->label(__('Annual days they have'))
                    ->state(fn (Staff $record): int => $this->balanceOf($record)->allowed())
                    ->description(fn (Staff $record): ?string => self::whyThatMany($this->balanceOf($record)))
                    ->alignEnd(),
                ...array_map(fn (LeaveKind $kind): TextColumn => TextColumn::make($kind->value)->label(__($kind->label()))
                    ->state(fn (Staff $record): ?int => $this->balanceOf($record)->taken($kind) ?: null)
                    ->placeholder('–')
                    ->toggleable()
                    ->alignEnd(), [LeaveKind::Sick, LeaveKind::Unpaid, LeaveKind::Other]),
            ])
            ->filters([
                SelectFilter::make('year')->label(__('Leave year'))
                    ->native(false)
                    ->options(fn (): array => self::yearOptions())
                    ->default(self::yearAround(self::today())[0]->toDateString())
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                    ->query(function (Builder $query, array $data): void {
                        $branchId = $data['value'] ?? null;

                        if (is_numeric($branchId) && app(CurrentStaff::class)->get()->worksAtEach([(int) $branchId])) {
                            $query->where(fn (Builder $query) => $query->where('works_at_all_branches', true)->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey((int) $branchId)));
                        }
                    }),
                SelectFilter::make('role')->label(__('Role'))
                    ->native(false)
                    ->options(fn (): array => Badges::options(StaffRole::class)),
            ])
            ->recordActions([$this->setDaysAction()]);
    }

    private function setDaysAction(): Action
    {
        return Action::make('setDays')->label(__('Set days'))
            ->icon(Heroicon::OutlinedPencilSquare)
            ->modalIcon(Heroicon::OutlinedSun)
            ->modalWidth(Width::Large)
            ->modalHeading(fn (Staff $record): string => __('Annual leave of :name', ['name' => (string) $record->user?->name]))
            ->modalDescription(fn (): string => $this->yearShown())
            ->visible(fn (Staff $record): bool => Gate::allows('setLeaveOf', [LeaveDay::class, $record]))
            ->fillForm(fn (Staff $record): array => ['days_a_year' => $this->balanceOf($record)->ownDays, 'extra_days' => $this->balanceOf($record)->extraDays])
            ->schema(fn (Staff $record): array => [
                TextInput::make('days_a_year')->label(__('Days every year'))
                    ->integer()->minValue(0)->maxValue(LeaveAllowance::MOST_DAYS)
                    ->suffix(__('days'))
                    ->placeholder((string) $this->balanceOf($record)->gymDays)
                    ->helperText(__('Leave it empty to give them what everyone at the gym has.')),
                TextInput::make('extra_days')->label(__('Extra days in this leave year'))
                    ->integer()->required()->minValue(0)->maxValue(LeaveAllowance::MOST_DAYS)
                    ->suffix(__('days'))
                    ->helperText(__('Such as days they didn\'t use the year before. They don\'t carry over by themselves.')),
            ])
            ->action(function (array $data, Staff $record): void {
                Gate::authorize('setLeaveOf', [LeaveDay::class, $record]);
                [$startsOn, $endsOn] = $this->year();
                LeaveAllowance::setFor($record, is_numeric($data['days_a_year']) ? (int) $data['days_a_year'] : null, (int) $data['extra_days'], $startsOn, $endsOn, app(CurrentStaff::class)->get());

                $this->balances = null;
                Notification::make()->success()->title(__('Saved.'))->send();
            });
    }

    /**
     * "20 every year, 3 extra", or nothing for someone with the gym's days.
     */
    private static function whyThatMany(LeaveBalance $balance): ?string
    {
        $parts = array_filter([
            $balance->ownDays === null ? null : __(':count every year', ['count' => $balance->ownDays]),
            $balance->extraDays === 0 ? null : __(':count extra', ['count' => $balance->extraDays]),
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }

    /**
     * The people whose leave the staff member sees, at their branches.
     *
     * @return Builder<Staff>
     */
    private static function people(): Builder
    {
        $staff = app(CurrentStaff::class)->get();
        $managed = array_values(array_filter(StaffRole::cases(), fn (StaffRole $role): bool => $role->isManagedBy($staff->role)));
        $branchIds = $staff->limitedToBranchIds();

        return Staff::query()
            ->with('user')
            ->where(fn (Builder $query) => $query
                ->whereKey($staff->id)
                ->orWhere(fn (Builder $query) => $query
                    ->whereIn('role', $managed)
                    // As Staff::covers(): nobody who also works at a branch they don't.
                    ->when($branchIds !== null, fn (Builder $query) => $query
                        ->where('works_at_all_branches', false)
                        ->whereDoesntHave('branches', fn (Builder $branches) => $branches->whereKeyNot($branchIds)))))
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'staff.user_id'));
    }

    private function balanceOf(Staff $person): LeaveBalance
    {
        if (! isset($this->balances[$person->id])) {
            $ids = array_map(fn (mixed $record): int => $record instanceof Staff ? $record->id : 0, Tables::pageRecords($this));
            $this->balances = LeaveBalances::of(app(CurrentOrganization::class)->get(), array_values(array_unique([...$ids, $person->id])), $this->year()[0]);
        }

        return $this->balances[$person->id];
    }

    private function yearShown(): string
    {
        [$startsOn, $endsOn] = $this->year();

        return __('Leave year from :from to :to.', ['from' => Dates::short($startsOn), 'to' => Dates::short($endsOn)]);
    }

    /**
     * The leave year chosen, or the one today is in.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function year(): array
    {
        $chosen = $this->tableFilters['year']['value'] ?? null;

        return self::yearAround(is_string($chosen) && isset(self::yearOptions()[$chosen]) ? CarbonImmutable::parse($chosen) : self::today());
    }

    /**
     * The next leave year, this one and the two before it.
     *
     * @return array<string, string>
     */
    private static function yearOptions(): array
    {
        [$startsOn, $endsOn] = self::yearAround(self::yearAround(self::today())[1]->addDay());
        $options = [];

        for ($i = 0; $i < 4; $i++) {
            $options[$startsOn->toDateString()] = __(':from to :to', ['from' => Dates::short($startsOn), 'to' => Dates::short($endsOn)]);
            [$startsOn, $endsOn] = self::yearAround($startsOn->subDay());
        }

        return $options;
    }

    /**
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private static function yearAround(CarbonImmutable $day): array
    {
        return GymRules::of(app(CurrentOrganization::class)->get())->leaveYear()->around($day);
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

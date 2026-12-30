<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Branches;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchOpeningHour;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Actions\BranchRulesAction;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\BranchClosures\BranchClosureResource;
use App\Filament\Staff\Resources\Branches\Pages\CreateBranch;
use App\Filament\Staff\Resources\Branches\Pages\EditBranch;
use App\Filament\Staff\Resources\Branches\Pages\ListBranches;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use UnitEnum;

/**
 * The gym's branches: owners add them, and owners and managers who work at
 * a branch change its details and opening hours, in the gym's time zone. A
 * branch without hours is always open. See ADR 0016 and ADR 0023.
 */
class BranchResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = Branch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 4;

    /** @var array<int, string> */
    private const WEEKDAYS = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * The weekdays, ISO numbered, in the staff member's language.
     *
     * @return array<int, string>
     */
    private static function weekdays(): array
    {
        return array_map(fn (string $weekday): string => __($weekday), self::WEEKDAYS);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Branch'))
                    ->description(__('Members belong to a home branch, and payments and check-ins are recorded where they happen.'))
                    ->icon(Heroicon::OutlinedBuildingStorefront)
                    ->columns(3)
                    ->schema([
                        TextInput::make('name')->label(__('Name'))->placeholder(__('Bole Branch'))->required()->maxLength(255),
                        TextInput::make('code')->label(__('Code'))
                            ->placeholder(__('BOLE'))
                            ->required()
                            ->extraInputAttributes(['style' => 'text-transform: uppercase'])
                            ->helperText(__('A short code, such as BOLE.'))
                            ->rules(fn (?Branch $record): array => [self::validCodeNoOtherBranchHas($record)]),
                        TextInput::make('address')->label(__('Address'))
                            ->placeholder(__('Bole Road, near Edna Mall'))
                            ->prefixIcon(Heroicon::OutlinedMapPin)
                            ->maxLength(255),
                        TextInput::make('cash_float_amount')->label(__('Opening float'))
                            ->prefix('ETB')
                            ->placeholder('500')
                            ->default('0')
                            ->helperText(__('The change the drawer starts with. Each cash count here expects it on top of the cash taken.'))
                            ->rules(fn (): array => [new ValidMoneyAmount])
                            ->visible(fn (?Branch $record): bool => app(CurrentStaff::class)->get()->role === StaffRole::Owner),
                    ]),
                Section::make(__('Numbers of its own'))
                    ->key('rules')
                    ->description(__('What this branch does differently from the rest of the gym. The others are under Gym settings.'))
                    ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                    ->visible(fn (?Branch $record): bool => $record !== null)
                    ->headerActions([BranchRulesAction::make()])
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema(fn (?Branch $record): array => $record === null ? [] : array_map(fn (GymRule $rule): TextEntry => TextEntry::make('own_'.$rule->value)
                        ->label(__($rule->label()))
                        ->state(fn (): ?string => ($own = BranchRules::of($record)->getAttribute($rule->value)) === null ? null : $rule->inWords($own))
                        ->weight(FontWeight::SemiBold)
                        ->placeholder(fn (): string => BranchRulesAction::sameAsTheGym($rule, $record)), BranchRulesAction::rules())),
                Section::make(__('Opening hours'))
                    ->description(__('In the gym\'s time zone. With no hours the branch is always open; once it has some, a day without hours is closed, and check-ins outside them are turned away. Holidays go under Closures.'))
                    ->icon(Heroicon::OutlinedClock)
                    ->schema([
                        Repeater::make('hours')
                            ->label(__('Opening hours'))
                            ->hiddenLabel()
                            ->addActionLabel(__('Add a day'))
                            ->maxItems(7)
                            ->columns(3)
                            ->defaultItems(0)
                            ->reorderable(false)
                            ->itemLabel(fn (array $state): ?string => self::weekdays()[(int) ($state['weekday'] ?? 0)] ?? null)
                            ->schema([
                                Select::make('weekday')->label(__('Weekday'))
                                    ->native(false)
                                    ->options(self::weekdays())
                                    ->required()
                                    ->distinct()
                                    ->live()
                                    ->validationMessages(['distinct' => __('Give each weekday once.')]),
                                TimePicker::make('opens_at')->label(__('Opens'))->seconds(false)->required()->prefixIcon(Heroicon::OutlinedSun),
                                TimePicker::make('closes_at')
                                    ->label(__('Closes'))
                                    ->seconds(false)
                                    ->required()
                                    ->prefixIcon(Heroicon::OutlinedMoon)
                                    ->different('opens_at')
                                    ->helperText(__('Earlier than opening means after midnight, such as 18:00–02:00.'))
                                    ->validationMessages(['different' => __('Closing must be a different time from opening.')]),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedBuildingStorefront, __('No branches'), __('Add the gym\'s branches, each with its opening hours.'))
            ->defaultSort('name')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(Branch::withHoursAndClosuresFrom(app(CurrentStaff::class)->get()->organization->today())))
            ->columns([
                TextColumn::make('name')->label(__('Name'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Branch $record): ?string => $record->address)
                    ->sortable(),
                TextColumn::make('code')->label(__('Code'))->badge()->color('gray')->fontFamily('mono'),
                TextColumn::make('hours')
                    ->label(__('Opening hours'))
                    ->state(fn (Branch $record): array => self::hoursOf($record))
                    ->listWithLineBreaks()
                    ->color('gray'),
                TextColumn::make('next_closure')
                    ->label(__('Next closure'))
                    ->state(fn (Branch $record): ?string => self::nextClosureOf($record))
                    ->badge()
                    ->color('warning')
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->placeholder(__('None soon'))
                    ->url(fn (Branch $record): string => BranchClosureResource::getUrl('index', ['filters' => ['branch' => ['value' => $record->id]]])),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBranches::route('/'),
            'create' => CreateBranch::route('/create'),
            'edit' => EditBranch::route('/{record}/edit'),
        ];
    }

    /**
     * Only the branches the staff member works at. Branch queries are
     * already limited to the current gym (ADR 0003).
     *
     * @return Builder<Branch>
     */
    public static function getEloquentQuery(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return Branch::query()->when($branchIds !== null, fn (Builder $query) => $query->whereKey($branchIds));
    }

    /**
     * Save the branch's details and its whole week of opening hours.
     *
     * @param  array<string, mixed>  $data
     */
    public static function saveBranch(Branch $branch, array $data): Branch
    {
        return DB::transaction(function () use ($branch, $data): Branch {
            $branch->fill(Arr::only($data, ['name', 'code', 'address']))->save();

            if (array_key_exists('cash_float_amount', $data) && app(CurrentStaff::class)->get()->role === StaffRole::Owner) {
                $branch->setCashFloat(Money::of(filled($data['cash_float_amount']) ? (string) $data['cash_float_amount'] : '0'));
            }

            /** @var list<array{weekday: int|string, opens_at: string, closes_at: string}> $hours */
            $hours = array_values((array) ($data['hours'] ?? []));

            $branch->replaceOpeningHours(array_map(fn (array $day): array => [
                'weekday' => (int) $day['weekday'],
                'opens_at' => substr($day['opens_at'], 0, 5).':00',
                'closes_at' => substr($day['closes_at'], 0, 5).':00',
            ], $hours));

            return $branch;
        });
    }

    /**
     * The branch's week as the form shows it.
     *
     * @return list<array{weekday: int, opens_at: string, closes_at: string}>
     */
    public static function weekOf(Branch $branch): array
    {
        return $branch->openingHours->map(fn (BranchOpeningHour $day): array => [
            'weekday' => $day->weekday,
            'opens_at' => substr((string) $day->opens_at, 0, 5),
            'closes_at' => substr((string) $day->closes_at, 0, 5),
        ])->values()->all();
    }

    /**
     * @return list<string>
     */
    private static function hoursOf(Branch $branch): array
    {
        if ($branch->openingHours->isEmpty()) {
            return [__('Always open')];
        }

        return array_map(
            fn (array $day): string => self::weekdays()[$day['weekday']]." {$day['opens_at']}–{$day['closes_at']}".($day['closes_at'] < $day['opens_at'] ? ' '.__('(next day)') : ''),
            self::weekOf($branch),
        );
    }

    /**
     * The branch's next closure in the coming 60 days, such as "Mon 26 Oct:
     * Repairs", or null.
     */
    private static function nextClosureOf(Branch $branch): ?string
    {
        $closure = $branch->closures->first();

        return $closure === null ? null : BranchClosureResource::daysOf($closure).': '.$closure->reason;
    }

    private static function validCodeNoOtherBranchHas(?Branch $ignoring): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoring): void {
            $code = Branch::tidyCode(is_string($value) ? $value : '');

            if (preg_match(Branch::CODE_PATTERN, $code) !== 1) {
                $fail(__('A code is 2 to 20 letters, digits or hyphens, such as BOLE.'));
            } elseif (Branch::codeTakenBy($code, $ignoring) !== null) {
                $fail(__('Another branch of this gym already has this code.'));
            }
        };
    }
}

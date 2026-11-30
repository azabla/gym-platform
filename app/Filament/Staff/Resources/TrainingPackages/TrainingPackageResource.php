<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\TrainingPackages;

use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\TrainingPackages\Pages\CreateTrainingPackage;
use App\Filament\Staff\Resources\TrainingPackages\Pages\EditTrainingPackage;
use App\Filament\Staff\Resources\TrainingPackages\Pages\ListTrainingPackages;
use App\Filament\Staff\Support\ActivityHistory;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The personal training the gym sells (ADR 0052): a number of sessions, the
 * days they must be used in, a price, and where it is sold. Managed like
 * plans: a name no other package has, branches the staff member works at, a
 * new price for future sales only.
 */
class TrainingPackageResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = TrainingPackage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Training;

    protected static ?int $navigationSort = 9;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Training package'))
                    ->description(__('Personal training as the desk sells it and members see it in the app.'))
                    ->icon(Heroicon::OutlinedRectangleStack)
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->label(__('Name'))
                            ->placeholder(__('10 sessions'))
                            ->required()
                            ->maxLength(255)
                            ->rules(fn (?TrainingPackage $record): array => [self::nameNoOtherPackageHas($record)]),
                        TextInput::make('price')->label(__('Price'))
                            ->required()
                            ->prefix('ETB')
                            ->placeholder('6,000')
                            ->live(onBlur: true)
                            ->helperText(__('A new price applies to future sales only.'))
                            ->rules(fn (): array => [new ValidMoneyAmount]),
                        Textarea::make('description')->label(__('Description'))
                            ->placeholder(__('One-to-one sessions with a trainer of your choice.'))
                            ->maxLength(1000)
                            ->rows(2)
                            ->autosize()
                            ->columnSpanFull(),
                    ]),
                Section::make(__('Sessions and days'))
                    ->description(__('How many sessions it holds, and how long the member has to use them.'))
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->columns(2)
                    ->schema([
                        TextInput::make('sessions_count')
                            ->label(__('Sessions'))
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(TrainingPackage::MOST_SESSIONS)
                            ->suffix(__('sessions'))
                            ->placeholder('10')
                            ->live(onBlur: true),
                        TextInput::make('valid_days')
                            ->label(__('Use within'))
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(TrainingPackage::MOST_DAYS)
                            ->suffix(__('days'))
                            ->placeholder('60')
                            ->live(onBlur: true)
                            ->helperText(__('Sessions not used by then are lost.')),
                        TextEntry::make('preview')
                            ->label(__('Bought today'))
                            ->columnSpanFull()
                            ->icon(Heroicon::OutlinedCalendar)
                            ->color('gray')
                            ->state(fn (Get $get): string => self::previewOf($get('price'), $get('sessions_count'), $get('valid_days'))),
                    ]),
                Section::make(__('Where it is sold'))
                    ->icon(Heroicon::OutlinedBuildingStorefront)
                    ->schema([
                        Select::make('branch_ids')
                            ->label(__('Branches'))
                            ->multiple()
                            ->native(false)
                            ->options(fn (): array => app(CurrentStaff::class)->get()->branchesWorkedAt()->pluck('name', 'id')->all())
                            ->required(fn (): bool => ! app(CurrentStaff::class)->get()->works_at_all_branches)
                            ->placeholder(__('Every branch'))
                            ->helperText(__('Leave empty to sell it at every branch.')),
                    ]),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedRectangleStack, __('No training packages yet'), __('Add the personal training you sell, such as 10 sessions in 60 days.'))
            ->defaultSort('price_minor')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('branches'))
            ->searchPlaceholder(__('Package name'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (TrainingPackage $record): ?string => $record->description === null ? null : str($record->description)->limit(60)->toString())
                    ->searchable()
                    ->sortable(),
                Tables::money('price', fn (TrainingPackage $record) => $record->price)->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('price_minor', $direction)),
                TextColumn::make('sessions_count')->label(__('Sessions'))
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn (int $state): string => trans_choice('{1} 1 session|[2,*] :count sessions', $state))
                    ->sortable(),
                TextColumn::make('valid_days')->label(__('Use within'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (int $state): string => trans_choice('{1} 1 day|[2,*] :count days', $state))
                    ->sortable(),
                Tables::money('price_per_session', fn (TrainingPackage $record) => $record->pricePerSession())->label(__('Per session'))->toggleable(),
                TextColumn::make('branches_list')
                    ->label(__('Sold at'))
                    ->badge()
                    ->color(fn (TrainingPackage $record): string => $record->available_at_all_branches ? 'primary' : 'gray')
                    ->state(fn (TrainingPackage $record): array => $record->available_at_all_branches ? [__('Every branch')] : $record->branches->sortBy('name')->pluck('name')->all()),
            ])
            ->filters([
                SelectFilter::make('branch')
                    ->label(__('Sold at'))
                    ->native(false)
                    ->options(fn (): array => self::onlyTheirBranchesQuery()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $query): Builder => $query
                            ->where('available_at_all_branches', true)
                            ->orWhereHas('branches', fn (Builder $branches): Builder => $branches->whereKey((int) $data['value'])))
                        : $query),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrainingPackages::route('/'),
            'create' => CreateTrainingPackage::route('/create'),
            'edit' => EditTrainingPackage::route('/{record}/edit'),
        ];
    }

    /**
     * Save the package from the form, and where it is sold: at the branches
     * chosen, or at every branch when none are, which only staff at all
     * branches may choose.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public static function savePackage(TrainingPackage $package, array $data): TrainingPackage
    {
        $staff = app(CurrentStaff::class)->get();
        $branchIds = array_map('intval', (array) ($data['branch_ids'] ?? []));

        if (! $staff->worksAtEach($branchIds === [] ? null : $branchIds)) {
            throw ValidationException::withMessages(['data.branch_ids' => __('Choose branches you work at.')]);
        }

        return DB::transaction(function () use ($package, $data, $branchIds): TrainingPackage {
            $package->fill([
                ...Arr::except($data, ['branch_ids', 'price']),
                'price' => Money::of((string) $data['price']),
            ])->save();

            if ($branchIds === []) {
                $package->makeAvailableAtAllBranches();
            } else {
                $package->makeAvailableOnlyAt(...Branch::query()->whereKey($branchIds)->get()->all());
            }

            return $package;
        });
    }

    public static function archiveAction(): Action
    {
        return Action::make('archive')->label(__('Archive'))
            ->color('danger')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->requiresConfirmation()
            ->modalHeading(__('Archive this training package?'))
            ->modalDescription(__('It is no longer on sale. Training already sold from it carries on.'))
            ->visible(fn (TrainingPackage $record): bool => Gate::allows('delete', $record))
            ->action(function (TrainingPackage $record, Action $action): void {
                $record->delete();

                Notification::make()->success()->title(__('Training package archived.'))->send();

                $action->redirect(self::getUrl('index'));
            });
    }

    /**
     * "Use by 28 Jan 2027, 600.00 ETB a session", from the form as it is
     * being filled in.
     */
    private static function previewOf(mixed $price, mixed $sessions, mixed $days): string
    {
        if (! is_numeric($sessions) || ! is_numeric($days) || (int) $sessions < 1 || (int) $days < 1 || (int) $days > TrainingPackage::MOST_DAYS) {
            return __('Fill in the sessions and days to see the dates.');
        }

        $package = new TrainingPackage(['sessions_count' => (int) $sessions, 'valid_days' => (int) $days]);
        $today = app(CurrentOrganization::class)->get()->today();
        $preview = __('Sessions to be used from :from to :to', ['from' => Dates::short($today), 'to' => Dates::short($package->endsOnFor($today))]);

        try {
            $package->price = Money::of(is_string($price) ? $price : '');
        } catch (InvalidMoneyAmount) {
            return "{$preview}.";
        }

        return __(':preview, :amount a session.', ['preview' => $preview, 'amount' => $package->pricePerSession()->format()]);
    }

    /**
     * The staff member's branches, for the branch filter.
     *
     * @return Builder<Branch>
     */
    private static function onlyTheirBranchesQuery(): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? Branch::query() : Branch::query()->whereKey($branchIds);
    }

    private static function nameNoOtherPackageHas(?TrainingPackage $ignoring): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoring): void {
            if (is_string($value) && TrainingPackage::nameTakenBy($value, $ignoring) !== null) {
                $fail(__('Another training package of this gym already has this name.'));
            }
        };
    }
}

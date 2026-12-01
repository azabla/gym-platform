<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ClassPassTypes;

use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\ClassPassTypes\Pages\CreateClassPassType;
use App\Filament\Staff\Resources\ClassPassTypes\Pages\EditClassPassType;
use App\Filament\Staff\Resources\ClassPassTypes\Pages\ListClassPassTypes;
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
 * The class passes the gym sells (ADR 0057): a number of classes, the days
 * they must be used in, a price, which classes they cover and where they are
 * sold. A drop-in is a pass of one class. Managed like training packages: a
 * name no other pass has, branches the staff member works at, a new price for
 * future sales only.
 */
class ClassPassTypeResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = ClassPassType::class;

    protected static ?string $modelLabel = 'class pass';

    protected static ?string $pluralModelLabel = 'class passes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Classes;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('Class pass'))
                    ->description(__('Classes members buy without a plan that includes them, as the desk sells them and members see them in the app.'))
                    ->icon(Heroicon::OutlinedTicket)
                    ->columns(2)
                    ->schema([
                        TextInput::make('name')->label(__('Name'))
                            ->placeholder(__('10 classes'))
                            ->required()
                            ->maxLength(255)
                            ->rules(fn (?ClassPassType $record): array => [self::nameNoOtherPassHas($record)]),
                        TextInput::make('price')->label(__('Price'))
                            ->required()
                            ->prefix('ETB')
                            ->placeholder('1,500')
                            ->live(onBlur: true)
                            ->helperText(__('A new price applies to future sales only.'))
                            ->rules(fn (): array => [new ValidMoneyAmount]),
                        Textarea::make('description')->label(__('Description'))
                            ->placeholder(__('Any group class, booked in the app or at the desk.'))
                            ->maxLength(1000)
                            ->rows(2)
                            ->autosize()
                            ->columnSpanFull(),
                    ]),
                Section::make(__('Classes and days'))
                    ->description(__('How many classes it holds, and how long the member has to use them. For a drop-in, 1 class.'))
                    ->icon(Heroicon::OutlinedCalendarDays)
                    ->columns(2)
                    ->schema([
                        TextInput::make('classes_count')
                            ->label(__('Classes'))
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(ClassPassType::MOST_CLASSES)
                            ->suffix(__('classes'))
                            ->placeholder('10')
                            ->live(onBlur: true),
                        TextInput::make('valid_days')
                            ->label(__('Use within'))
                            ->required()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(ClassPassType::MOST_DAYS)
                            ->suffix(__('days'))
                            ->placeholder('60')
                            ->live(onBlur: true)
                            ->helperText(__('Classes not used by then are lost.')),
                        TextEntry::make('preview')
                            ->label(__('Bought today'))
                            ->columnSpanFull()
                            ->icon(Heroicon::OutlinedCalendar)
                            ->color('gray')
                            ->state(fn (Get $get): string => self::previewOf($get('price'), $get('classes_count'), $get('valid_days'))),
                    ]),
                Section::make(__('Classes it covers'))
                    ->description(__('A member can book these classes with the pass.'))
                    ->icon(Heroicon::OutlinedSquares2x2)
                    ->schema([
                        Select::make('class_type_ids')
                            ->label(__('Classes'))
                            ->multiple()
                            ->native(false)
                            ->options(fn (): array => ClassType::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->placeholder(__('Every class'))
                            ->helperText(__('Leave empty for every class.')),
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
                            ->helperText(__('Leave empty to sell it at every branch. The pass is used for classes at the branches it is sold at.')),
                    ]),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedTicket, __('No class passes yet'), __('Add the class passes you sell, such as 10 classes in 60 days, or a drop-in of 1 class.'))
            ->defaultSort('price_minor')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['branches', 'classTypes']))
            ->searchPlaceholder(__('Pass name'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (ClassPassType $record): ?string => $record->description === null ? null : str($record->description)->limit(60)->toString())
                    ->searchable()
                    ->sortable(),
                Tables::money('price', fn (ClassPassType $record) => $record->price)->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('price_minor', $direction)),
                TextColumn::make('classes_count')->label(__('Classes'))
                    ->badge()
                    ->color('info')
                    ->formatStateUsing(fn (int $state): string => trans_choice('{1} 1 class|[2,*] :count classes', $state))
                    ->sortable(),
                TextColumn::make('valid_days')->label(__('Use within'))
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (int $state): string => trans_choice('{1} 1 day|[2,*] :count days', $state))
                    ->sortable(),
                Tables::money('price_per_class', fn (ClassPassType $record) => $record->pricePerClass())->label(__('Per class'))->toggleable(),
                TextColumn::make('covers')
                    ->label(__('Covers'))
                    ->badge()
                    ->color(fn (ClassPassType $record): string => $record->covers_every_class ? 'primary' : 'gray')
                    ->state(fn (ClassPassType $record): array => $record->covers_every_class ? [__('Every class')] : $record->classTypes->sortBy('name')->pluck('name')->all()),
                TextColumn::make('branches_list')
                    ->label(__('Sold at'))
                    ->badge()
                    ->color(fn (ClassPassType $record): string => $record->available_at_all_branches ? 'primary' : 'gray')
                    ->state(fn (ClassPassType $record): array => $record->available_at_all_branches ? [__('Every branch')] : $record->branches->sortBy('name')->pluck('name')->all())
                    ->toggleable(),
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
                SelectFilter::make('class_type')
                    ->label(__('Covers'))
                    ->native(false)
                    ->options(fn (): array => ClassType::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where(fn (Builder $query): Builder => $query
                            ->where('covers_every_class', true)
                            ->orWhereHas('classTypes', fn (Builder $classTypes): Builder => $classTypes->whereKey((int) $data['value'])))
                        : $query),
                SelectFilter::make('kind')
                    ->label(__('Kind'))
                    ->native(false)
                    ->options(['drop_in' => __('Drop-in (1 class)'), 'pack' => __('Pack of classes')])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'drop_in' => $query->where('classes_count', 1),
                        'pack' => $query->where('classes_count', '>', 1),
                        default => $query,
                    }),
            ])
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListClassPassTypes::route('/'),
            'create' => CreateClassPassType::route('/create'),
            'edit' => EditClassPassType::route('/{record}/edit'),
        ];
    }

    /**
     * Save the pass type from the form, which classes it covers (every class
     * when none are chosen), and where it is sold: at the branches chosen,
     * or at every branch when none are, which only staff at all branches may
     * choose.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public static function savePassType(ClassPassType $passType, array $data): ClassPassType
    {
        $staff = app(CurrentStaff::class)->get();
        $branchIds = array_map('intval', (array) ($data['branch_ids'] ?? []));
        $classTypeIds = array_map('intval', (array) ($data['class_type_ids'] ?? []));

        if (! $staff->worksAtEach($branchIds === [] ? null : $branchIds)) {
            throw ValidationException::withMessages(['data.branch_ids' => __('Choose branches you work at.')]);
        }

        return DB::transaction(function () use ($passType, $data, $branchIds, $classTypeIds): ClassPassType {
            $passType->fill([
                ...Arr::except($data, ['branch_ids', 'class_type_ids', 'price']),
                'price' => Money::of((string) $data['price']),
            ])->save();

            if ($branchIds === []) {
                $passType->makeAvailableAtAllBranches();
            } else {
                $passType->makeAvailableOnlyAt(...Branch::query()->whereKey($branchIds)->get()->all());
            }

            if ($classTypeIds === []) {
                $passType->coverEveryClass();
            } else {
                $passType->coverOnly(...ClassType::query()->whereKey($classTypeIds)->get()->all());
            }

            return $passType;
        });
    }

    public static function archiveAction(): Action
    {
        return Action::make('archive')->label(__('Archive'))
            ->color('danger')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->requiresConfirmation()
            ->modalHeading(__('Archive this class pass?'))
            ->modalDescription(__('It is no longer on sale. Passes already sold can still be used.'))
            ->visible(fn (ClassPassType $record): bool => Gate::allows('delete', $record))
            ->action(function (ClassPassType $record, Action $action): void {
                $record->delete();

                Notification::make()->success()->title(__('Class pass archived.'))->send();

                $action->redirect(self::getUrl('index'));
            });
    }

    /**
     * "Classes to be used from 1 Dec 2026 to 29 Jan 2027, 150.00 ETB a
     * class.", from the form as it is being filled in.
     */
    private static function previewOf(mixed $price, mixed $classes, mixed $days): string
    {
        if (! is_numeric($classes) || ! is_numeric($days) || (int) $classes < 1 || (int) $days < 1 || (int) $days > ClassPassType::MOST_DAYS) {
            return __('Fill in the classes and days to see the dates.');
        }

        $passType = new ClassPassType(['classes_count' => (int) $classes, 'valid_days' => (int) $days]);
        $today = app(CurrentOrganization::class)->get()->today();
        $preview = __('Classes to be used from :from to :to', ['from' => Dates::short($today), 'to' => Dates::short($passType->endsOnFor($today))]);

        try {
            $passType->price = Money::of(is_string($price) ? $price : '');
        } catch (InvalidMoneyAmount) {
            return "{$preview}.";
        }

        return __(':preview, :amount a class.', ['preview' => $preview, 'amount' => $passType->pricePerClass()->format()]);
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

    private static function nameNoOtherPassHas(?ClassPassType $ignoring): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignoring): void {
            if (is_string($value) && ClassPassType::nameTakenBy($value, $ignoring) !== null) {
                $fail(__('Another class pass of this gym already has this name.'));
            }
        };
    }
}

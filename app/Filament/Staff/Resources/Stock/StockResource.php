<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Stock;

use App\Domains\Billing\Exceptions\StockRefused;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Stock\Pages\ListStock;
use App\Filament\Staff\Resources\StockMovements\StockMovementResource;
use App\Filament\Staff\Support\Tables;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * How many of each product the desk has at the staff member's branches
 * (ADR 0073), low ones marked, with Receive delivery and Count stock. The
 * changes behind each level are under Stock changes.
 */
class StockResource extends Resource
{
    protected static ?string $model = Product::class;

    protected static ?string $slug = 'stock';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 7;

    /** @var array{key: string, levels: array<int, array<int, int>>}|null */
    private static ?array $page = null;

    public static function canViewAny(): bool
    {
        return Gate::allows('viewAny', StockMovement::class);
    }

    public static function getModelLabel(): string
    {
        return __('stock');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Stock');
    }

    public static function getNavigationLabel(): string
    {
        return __('Stock');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedCube, __('No products yet'), __('An owner adds what the desk sells under Gym setup > Products; then receive a delivery here.'))
            ->defaultSort('name')
            ->searchPlaceholder(__('Product'))
            ->columns([
                TextColumn::make('name')->label(__('Product'))->weight(FontWeight::SemiBold)->searchable()->sortable(),
                ...array_map(fn (Branch $branch): TextColumn => TextColumn::make("at_{$branch->id}")
                    ->label(self::branches() === [] || count(self::branches()) === 1 ? __('In stock') : __('At :branch', ['branch' => $branch->name]))
                    ->state(fn (Product $record, HasTable $livewire): int => self::pageLevelOf($record, $branch, $livewire))
                    ->alignEnd()
                    ->weight(FontWeight::Bold)
                    ->badge()
                    ->color(fn (Product $record, int $state): string => $record->isLowAt($state) ? 'danger' : 'success')
                    ->icon(fn (Product $record, int $state): ?Heroicon => $record->isLowAt($state) ? Heroicon::OutlinedExclamationTriangle : null), self::branches()),
                TextColumn::make('low_stock_at')->label(__('Running low at'))->numeric()->alignEnd()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Filter::make('low')->label(__('Running low'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereKey(self::lowProductIds())),
            ])
            ->recordActions([
                self::countAction(),
                Action::make('changes')->label(__('Changes'))
                    ->icon(Heroicon::OutlinedQueueList)
                    ->color('gray')
                    ->url(fn (Product $record): string => StockMovementResource::getUrl('index', ['filters' => ['product' => ['value' => $record->id]]])),
            ]);
    }

    /**
     * Products being sold, not archived ones.
     *
     * @return Builder<Product>
     */
    public static function getEloquentQuery(): Builder
    {
        return Product::query();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStock::route('/'),
        ];
    }

    public static function receiveAction(): Action
    {
        return Action::make('receive')
            ->label(__('Receive delivery'))
            ->icon(Heroicon::OutlinedTruck)
            ->modalIcon(Heroicon::OutlinedTruck)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalDescription(__('Add what came in at a branch; each product\'s stock there goes up by it.'))
            ->visible(fn (): bool => Gate::allows('receive', StockMovement::class))
            ->schema([
                Section::make()->schema([
                    Select::make('branch_id')->label(__('Branch'))
                        ->required()
                        ->native(false)
                        ->options(fn (): array => self::staff()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->default(fn (): ?int => MemberResource::onlyBranchWorkedAt()),
                    Repeater::make('lines')->label(__('What came'))
                        ->addActionLabel(__('Add a product'))
                        ->columns(['default' => 1, 'md' => 3])
                        ->minItems(1)
                        ->maxItems(50)
                        ->defaultItems(1)
                        ->reorderable(false)
                        ->schema([
                            Select::make('product_id')->label(__('Product'))
                                ->required()
                                ->native(false)
                                ->searchable()
                                ->options(fn (): array => Product::query()->orderBy('name')->pluck('name', 'id')->all())
                                ->columnSpan(2),
                            TextInput::make('quantity')->label(__('How many'))->required()->integer()->minValue(1)->maxValue(StockMovement::MOST_QUANTITY)->placeholder('24'),
                        ]),
                    TextInput::make('note')->label(__('Note'))->maxLength(200)->placeholder(__('Supplier, invoice number')),
                ]),
            ])
            ->action(function (array $data, Action $action): void {
                $lines = [];

                foreach ($data['lines'] ?? [] as $line) {
                    $lines[] = ['product' => Product::query()->findOrFail((int) $line['product_id']), 'quantity' => (int) $line['quantity']];
                }

                try {
                    $received = StockMovement::receive(self::staff(), Branch::query()->findOrFail((int) $data['branch_id']), $lines, $data['note'] ?? null);
                } catch (StockRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(trans_choice('{1} Delivery of 1 product received.|[2,*] Delivery of :count products received.', count($received)))
                    ->send();
            });
    }

    private static function countAction(): Action
    {
        return Action::make('count')
            ->label(__('Count'))
            ->icon(Heroicon::OutlinedCalculator)
            ->modalIcon(Heroicon::OutlinedCalculator)
            ->modalHeading(fn (Product $record): string => __('Count :product', ['product' => $record->name]))
            ->modalDescription(__('Say how many are on the shelf. The difference from what the system expected is recorded, and in the money log; a shortfall is flagged.'))
            ->visible(fn (): bool => Gate::allows('count', StockMovement::class))
            ->schema([
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    Select::make('branch_id')->label(__('Branch'))
                        ->required()
                        ->native(false)
                        ->options(fn (): array => self::staff()->branchesWorkedAt()->pluck('name', 'id')->all())
                        ->default(fn (): ?int => MemberResource::onlyBranchWorkedAt()),
                    TextInput::make('counted')->label(__('Counted'))->required()->integer()->minValue(0)->maxValue(999999),
                ]),
                TextInput::make('note')->label(__('Note'))->maxLength(200)->placeholder(__('Two bottles broken')),
            ])
            ->action(function (Product $record, array $data, Action $action): void {
                try {
                    $movement = StockMovement::count(self::staff(), Branch::query()->findOrFail((int) $data['branch_id']), $record, (int) $data['counted'], $data['note'] ?? null);
                } catch (StockRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(match (true) {
                        $movement->change === 0 => __('Counted :counted, as expected.', ['counted' => $movement->counted]),
                        $movement->change < 0 => trans_choice('{1} Counted :counted: 1 missing.|[2,*] Counted :counted: :count missing.', -$movement->change, ['counted' => $movement->counted]),
                        default => trans_choice('{1} Counted :counted: 1 more than expected.|[2,*] Counted :counted: :count more than expected.', $movement->change, ['counted' => $movement->counted]),
                    })
                    ->send();
            });
    }

    /**
     * The branches the staff member works at, one column each.
     *
     * @return list<Branch>
     */
    private static function branches(): array
    {
        return array_values(self::staff()->branchesWorkedAt()->all());
    }

    /**
     * The product's level at the branch, looked up once for the page's
     * products, and again after any stock change.
     */
    private static function pageLevelOf(Product $product, Branch $branch, HasTable $livewire): int
    {
        $ids = array_map(fn ($record): int => (int) $record->getKey(), Tables::pageRecords($livewire));
        $key = implode(',', $ids).'@'.(int) StockMovement::query()->max('id');

        if (self::$page === null || self::$page['key'] !== $key) {
            self::$page = ['key' => $key, 'levels' => StockMovement::levels(self::branchIds())];
        }

        return self::$page['levels'][$product->id][$branch->id] ?? 0;
    }

    /**
     * Products running low at any of the staff member's branches that stock
     * them, or never stocked at any of them.
     *
     * @return list<int>
     */
    private static function lowProductIds(): array
    {
        $levels = StockMovement::levels(self::branchIds());
        $low = [];

        foreach (Product::query()->get(['id', 'low_stock_at']) as $product) {
            $atBranches = $levels[$product->id] ?? [];

            if ($atBranches === [] || array_filter($atBranches, fn (int $level): bool => $product->isLowAt($level)) !== []) {
                $low[] = $product->id;
            }
        }

        return $low;
    }

    /**
     * @return list<int>
     */
    private static function branchIds(): array
    {
        return array_map(fn (Branch $branch): int => $branch->id, self::branches());
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }
}

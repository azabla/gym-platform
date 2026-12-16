<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\StockMovements;

use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Every change to stock at the staff member's branches (ADR 0073), newest
 * first: deliveries, sales, voided sales and counts, with who made them.
 */
class StockMovementResource extends Resource
{
    protected static ?string $model = StockMovement::class;

    protected static ?string $slug = 'stock-changes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 8;

    public static function getModelLabel(): string
    {
        return __('stock change');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Stock changes');
    }

    public static function getNavigationLabel(): string
    {
        return __('Stock changes');
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedQueueList, __('No stock changes'), __('Deliveries, sales and counts at your branches show here.'))
            ->defaultSort('id', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['product', 'branch', 'staff.user']))
            ->columns([
                TextColumn::make('moved_at')->label(__('When'))->formatStateUsing(Dates::asDateTime(app(CurrentOrganization::class)->get()->timezone))->sortable(),
                TextColumn::make('product.name')->label(__('Product'))->weight(FontWeight::SemiBold),
                TextColumn::make('kind')->label(__('What'))
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::kinds()[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        StockMovement::DELIVERY => 'success',
                        StockMovement::SALE => 'info',
                        StockMovement::SALE_VOIDED => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('change')->label(__('Change'))
                    ->alignEnd()
                    ->weight(FontWeight::Bold)
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? "+{$state}" : (string) $state)
                    ->color(fn (int $state): string => $state < 0 ? 'danger' : ($state > 0 ? 'success' : 'gray')),
                TextColumn::make('counted')->label(__('Counted'))->alignEnd()->placeholder('—')->toggleable(),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                TextColumn::make('staff.user.name')->label(__('By'))->placeholder(__('No one'))->toggleable(),
                TextColumn::make('note')->label(__('Note'))->placeholder(__('No note'))->limit(40)->toggleable(),
            ])
            ->filters([
                SelectFilter::make('product')->label(__('Product'))
                    ->native(false)
                    ->searchable()
                    ->options(fn (): array => Product::query()->withTrashed()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('product_id', (int) $data['value']) : $query),
                SelectFilter::make('kind')->label(__('What'))
                    ->native(false)
                    ->options(self::kinds()),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::onlyTheirBranches($query)),
                SelectFilter::make('staff')->label(__('By'))
                    ->native(false)
                    ->relationship('staff', 'id', fn (Builder $query): Builder => $query->with('user'))
                    ->getOptionLabelFromRecordUsing(fn ($record): string => (string) $record->user?->name),
                Tables::dateRange('moved', 'moved_at', __('When'), isMoment: true),
            ]);
    }

    /**
     * Changes at the staff member's branches.
     *
     * @return Builder<StockMovement>
     */
    public static function getEloquentQuery(): Builder
    {
        return StockMovement::query()->atBranches(app(CurrentStaff::class)->get()->limitedToBranchIds());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStockMovements::route('/'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function kinds(): array
    {
        return [
            StockMovement::DELIVERY => __('Delivery'),
            StockMovement::SALE => __('Sale'),
            StockMovement::SALE_VOIDED => __('Sale voided'),
            StockMovement::COUNT => __('Count'),
        ];
    }

    /**
     * @param  Builder<Branch>  $query
     * @return Builder<Branch>
     */
    private static function onlyTheirBranches(Builder $query): Builder
    {
        $branchIds = app(CurrentStaff::class)->get()->limitedToBranchIds();

        return $branchIds === null ? $query : $query->whereKey($branchIds);
    }
}

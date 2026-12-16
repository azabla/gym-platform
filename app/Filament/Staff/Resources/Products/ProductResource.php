<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Products;

use App\Domains\Billing\Models\Product;
use App\Domains\Shared\Money\Exceptions\InvalidMoneyAmount;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Products\Pages\ListProducts;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * What the gym sells at the desk (ADR 0073), such as water or a protein
 * bar: a price, what it cost if known, and when its stock is running low.
 * Owners keep the list; a new price applies to sales after.
 */
class ProductResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = Product::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 8;

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedShoppingBag, __('No products yet'), __('Add what the desk sells, such as water or a protein bar, then receive its stock under Stock.'))
            ->defaultSort('name')
            ->searchPlaceholder(__('Name'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight(FontWeight::SemiBold)->searchable()->sortable(),
                Tables::money('price', fn (Product $record): Money => $record->price, __('Price'))->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('price_minor', $direction)),
                Tables::money('cost', fn (Product $record): ?Money => $record->cost(), __('Cost'))->placeholder(__('Not set'))->toggleable(),
                TextColumn::make('low_stock_at')->label(__('Running low at'))->numeric()->alignEnd()->toggleable(),
                TextColumn::make('deleted_at')->label(__('Archived'))->date('j M Y')->placeholder(__('No'))->toggleable(),
            ])
            ->filters([
                TrashedFilter::make()->label(__('Archived'))->native(false),
            ])
            ->recordActions([
                Action::make('change')->label(__('Change'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->modalIcon(Heroicon::OutlinedPencilSquare)
                    ->modalDescription(__('A new price applies to sales after; past sales keep theirs.'))
                    ->visible(fn (Product $record): bool => ! $record->trashed() && Gate::allows('update', $record))
                    ->fillForm(fn (Product $record): array => [
                        'name' => $record->name,
                        'price' => $record->price->toDecimal(),
                        'cost' => $record->cost()?->toDecimal(),
                        'low_stock_at' => $record->low_stock_at,
                    ])
                    ->schema(self::fields())
                    ->action(function (Product $record, array $data): void {
                        $record->fill(self::valuesFrom($data))->save();
                        Notification::make()->success()->title(__('Product saved.'))->send();
                    }),
                Action::make('archive')->label(__('Archive'))
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('It can no longer be sold or received. Past sales and its stock changes stay.'))
                    ->visible(fn (Product $record): bool => ! $record->trashed() && Gate::allows('delete', $record))
                    ->action(function (Product $record): void {
                        $record->delete();
                        Notification::make()->success()->title(__('Product archived.'))->send();
                    }),
                Action::make('restore')->label(__('Restore'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->visible(fn (Product $record): bool => $record->trashed() && Gate::allows('restore', $record))
                    ->action(function (Product $record): void {
                        $record->restore();
                        Notification::make()->success()->title(__('Product restored.'))->send();
                    }),
            ]);
    }

    /**
     * @return Builder<Product>
     */
    public static function getEloquentQuery(): Builder
    {
        return Product::query()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProducts::route('/'),
        ];
    }

    public static function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label(__('New product'))
            ->modalHeading(__('New product'))
            ->modalIcon(Heroicon::OutlinedShoppingBag)
            ->modalDescription(__('Its stock starts at nothing at each branch; receive a delivery under Stock.'))
            ->schema(self::fields())
            ->using(fn (array $data): Product => Product::query()->create(self::valuesFrom($data)));
    }

    /**
     * @return list<Grid|TextInput>
     */
    private static function fields(): array
    {
        return [
            TextInput::make('name')->label(__('Name'))->placeholder(__('Water 500 ml'))->required()->maxLength(100),
            Grid::make(['default' => 1, 'md' => 3])->schema([
                TextInput::make('price')->label(__('Price'))->prefix('ETB')->placeholder('25')->required()
                    ->rules(fn (): array => [new ValidMoneyAmount, self::moreThanZero()]),
                TextInput::make('cost')->label(__('Cost'))->prefix('ETB')->placeholder('15')
                    ->helperText(__('Optional: what one cost the gym, for the margin in the Shop sales report.'))
                    ->rules([new ValidMoneyAmount]),
                TextInput::make('low_stock_at')->label(__('Running low at'))->integer()->minValue(0)->maxValue(9999)->default(5)->required()
                    ->helperText(__('Marked as running low at a branch with this many or fewer.')),
            ]),
        ];
    }

    private static function moreThanZero(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            try {
                $isZero = is_string($value) && Money::of($value)->isZero();
            } catch (InvalidMoneyAmount) {
                return;
            }

            if ($isZero) {
                $fail(__('The price must be more than zero.'));
            }
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, price: Money, cost_minor: int|null, low_stock_at: int}
     */
    private static function valuesFrom(array $data): array
    {
        return [
            'name' => trim((string) $data['name']),
            'price' => Money::of((string) $data['price']),
            'cost_minor' => filled($data['cost'] ?? null) ? Money::of((string) $data['cost'])->minor : null,
            'low_stock_at' => (int) $data['low_stock_at'],
        ];
    }
}

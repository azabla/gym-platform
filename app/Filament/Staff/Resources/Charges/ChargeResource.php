<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Charges;

use App\Domains\Billing\Models\Charge;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Charges\Pages\ListCharges;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use App\Rules\ValidMoneyAmount;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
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
 * The gym's price list of charges for invoices (ADR 0071), such as "Locker
 * for a month, 300 ETB", which staff pick for an invoice line. Owners keep
 * it; a new price applies to invoices raised after.
 */
class ChargeResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = Charge::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::GymSetup;

    protected static ?int $navigationSort = 7;

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedTag, __('No charges yet'), __('Add what the gym charges for besides plans, such as a locker for a month or a towel, to pick it on invoices.'))
            ->defaultSort('name')
            ->searchPlaceholder(__('Name'))
            ->columns([
                TextColumn::make('name')->label(__('Name'))->weight(FontWeight::SemiBold)->searchable()->sortable(),
                Tables::money('price', fn (Charge $record): Money => $record->price, __('Price'))->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('price_minor', $direction)),
                TextColumn::make('deleted_at')->label(__('Archived'))->date('j M Y')->placeholder(__('No'))->toggleable(),
            ])
            ->filters([
                TrashedFilter::make()->label(__('Archived'))->native(false),
            ])
            ->recordActions([
                Action::make('change')->label(__('Change'))
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->visible(fn (Charge $record): bool => ! $record->trashed() && Gate::allows('update', $record))
                    ->fillForm(fn (Charge $record): array => ['name' => $record->name, 'price' => $record->price->toDecimal()])
                    ->schema(self::fields())
                    ->action(function (Charge $record, array $data): void {
                        $record->fill(['name' => trim((string) $data['name']), 'price' => Money::of((string) $data['price'])])->save();
                        Notification::make()->success()->title(__('Charge saved.'))->send();
                    }),
                Action::make('archive')->label(__('Archive'))
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(__('It can no longer be picked for new invoices. Invoices already raised keep their lines.'))
                    ->visible(fn (Charge $record): bool => ! $record->trashed() && Gate::allows('delete', $record))
                    ->action(function (Charge $record): void {
                        $record->delete();
                        Notification::make()->success()->title(__('Charge archived.'))->send();
                    }),
                Action::make('restore')->label(__('Restore'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->visible(fn (Charge $record): bool => $record->trashed() && Gate::allows('restore', $record))
                    ->action(function (Charge $record): void {
                        $record->restore();
                        Notification::make()->success()->title(__('Charge restored.'))->send();
                    }),
            ]);
    }

    /**
     * @return Builder<Charge>
     */
    public static function getEloquentQuery(): Builder
    {
        return Charge::query()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCharges::route('/'),
        ];
    }

    public static function createAction(): CreateAction
    {
        return CreateAction::make()
            ->label(__('New charge'))
            ->modalHeading(__('New charge'))
            ->schema(self::fields())
            ->using(fn (array $data): Charge => Charge::query()->create(['name' => trim((string) $data['name']), 'price' => Money::of((string) $data['price'])]));
    }

    /**
     * @return list<TextInput>
     */
    private static function fields(): array
    {
        return [
            TextInput::make('name')->label(__('Name'))->placeholder(__('Locker for a month'))->required()->maxLength(100),
            TextInput::make('price')->label(__('Price'))->prefix('ETB')->placeholder('300')->required()
                ->helperText(__('A new price applies to invoices raised after.'))
                ->rules([new ValidMoneyAmount]),
        ];
    }
}

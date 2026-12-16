<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\ShopSales;

use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Exceptions\ShopSaleRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\ShopSaleLine;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\ShopSales\Pages\ListShopSales;
use App\Filament\Staff\Resources\ShopSales\Pages\ViewShopSale;
use App\Filament\Staff\Support\ActivityHistory;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Sales at the desk shop (ADR 0073): each with its products, how it was
 * paid (at once, or on an invoice to pay later) and who sold it. Staff
 * limited to some branches see the sales at theirs. Sell from here or a
 * member's page; void from a sale's page.
 */
class ShopSaleResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = ShopSale::class;

    protected static ?string $slug = 'shop-sales';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 7;

    protected static ?string $recordTitleAttribute = 'number';

    public static function getModelLabel(): string
    {
        return __('shop sale');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Shop sales');
    }

    public static function getNavigationLabel(): string
    {
        return __('Shop sales');
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof ShopSale ? $record->label() : __('Shop sale');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('At a glance'))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 4])->schema([
                            TextEntry::make('status')->label(__('Status'))
                                ->badge()
                                ->state(fn (ShopSale $record): string => self::statusOf($record))
                                ->color(fn (ShopSale $record): string => $record->voided_at === null ? 'success' : 'danger'),
                            TextEntry::make('total')->label(__('Total'))
                                ->state(fn (ShopSale $record): string => $record->total->format())
                                ->weight(FontWeight::Bold),
                            TextEntry::make('paid')->label(__('How it is paid'))
                                ->state(fn (ShopSale $record): string => self::howPaid($record))
                                ->url(fn (ShopSale $record): ?string => $record->invoice_id !== null && InvoiceResource::canViewAny() ? InvoiceResource::getUrl('view', ['record' => $record->invoice_id]) : null),
                            TextEntry::make('items')->label(__('Items'))
                                ->state(fn (ShopSale $record): int => (int) $record->lines->sum('quantity')),
                        ]),
                    ]),
                Section::make(__('Sale'))
                    ->icon(Heroicon::OutlinedShoppingBag)
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('member')
                            ->label(__('Member'))
                            ->weight(FontWeight::SemiBold)
                            ->state(fn (ShopSale $record): string => $record->member === null ? __('Walk-in') : $record->member->full_name)
                            ->url(fn (ShopSale $record): ?string => $record->member !== null && MemberResource::canView($record->member) ? MemberResource::getUrl('view', ['record' => $record->member_id]) : null),
                        TextEntry::make('number')->label(__('Number'))
                            ->state(fn (ShopSale $record): string => $record->label())
                            ->badge()
                            ->color('primary'),
                        TextEntry::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                        TextEntry::make('sold')->label(__('Sold'))
                            ->state(fn (ShopSale $record): string => __(':date by :name', ['date' => Dates::long($record->sold_on), 'name' => (string) $record->soldBy?->user?->name])),
                        TextEntry::make('void_reason')->label(__('Why it was voided'))
                            ->visible(fn (ShopSale $record): bool => $record->voided_at !== null)
                            ->state(fn (ShopSale $record): string => __(':reason (by :name)', ['reason' => (string) $record->void_reason, 'name' => (string) $record->voidedBy?->user?->name]))
                            ->columnSpan(2),
                    ]),
                Section::make(__('Products'))
                    ->description(__('What was sold, at the price then.'))
                    ->icon(Heroicon::OutlinedListBullet)
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->hiddenLabel()
                            ->columns(['default' => 2, 'md' => 4])
                            ->schema([
                                TextEntry::make('description')->label(__('Product'))->weight(FontWeight::SemiBold),
                                TextEntry::make('quantity')->label(__('How many')),
                                TextEntry::make('unit_price')->label(__('Price each'))
                                    ->state(fn (ShopSaleLine $record): string => $record->unit_price->format()),
                                TextEntry::make('amount')->label(__('Amount'))
                                    ->state(fn (ShopSaleLine $record): string => $record->amount->format())
                                    ->weight(FontWeight::Bold),
                            ]),
                    ]),
                Section::make(__('Payments'))
                    ->description(__('Money taken for it; a sale on an invoice is paid on the invoice.'))
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->visible(fn (ShopSale $record): bool => $record->invoice_id === null)
                    ->schema([
                        TextEntry::make('payments_taken')
                            ->hiddenLabel()
                            ->state(fn (ShopSale $record): array => self::paymentLinesOf($record))
                            ->listWithLineBreaks()
                            ->bulleted(),
                    ]),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedShoppingBag, __('No shop sales here'), __('Sell products with Sell products, or change the filters.'))
            ->defaultSort('number', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'branch', 'soldBy.user', 'invoice', 'payments'])->withSum('lines', 'quantity'))
            ->searchPlaceholder(__('Member name'))
            ->columns([
                TextColumn::make('number')->label(__('Number'))
                    ->formatStateUsing(fn (ShopSale $record): string => $record->label())
                    ->weight(FontWeight::SemiBold)
                    ->sortable(),
                TextColumn::make('member.full_name')
                    ->label(__('Member'))
                    ->placeholder(__('Walk-in'))
                    ->searchable(),
                Tables::money('total', fn (ShopSale $record) => $record->total),
                TextColumn::make('how_paid')->label(__('How it is paid'))
                    ->state(fn (ShopSale $record): string => self::howPaid($record))
                    ->badge()
                    ->color(fn (ShopSale $record): string => $record->invoice_id === null ? 'gray' : 'warning'),
                TextColumn::make('status')->label(__('Status'))
                    ->state(fn (ShopSale $record): string => self::statusOf($record))
                    ->badge()
                    ->color(fn (ShopSale $record): string => $record->voided_at === null ? 'success' : 'danger'),
                TextColumn::make('sold_on')->label(__('Sold on'))->formatStateUsing(Dates::asDate())->sortable(),
                TextColumn::make('lines_sum_quantity')->label(__('Items'))->numeric()->toggleable(),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray')->toggleable(),
                TextColumn::make('soldBy.user.name')->label(__('Sold by'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(['sold' => __('Sold'), 'voided' => __('Voided')])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'sold' => $query->whereNull('voided_at'),
                        'voided' => $query->whereNotNull('voided_at'),
                        default => $query,
                    }),
                SelectFilter::make('paid')->label(__('How it is paid'))
                    ->native(false)
                    ->options(['now' => __('Paid at once'), 'invoice' => __('On an invoice')])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        'now' => $query->whereNull('invoice_id'),
                        'invoice' => $query->whereNotNull('invoice_id'),
                        default => $query,
                    }),
                Filter::make('walk_in')->label(__('Walk-ins'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->whereNull('member_id')),
                SelectFilter::make('member')->label(__('Member'))
                    ->native(false)
                    ->relationship('member', 'full_name')
                    ->searchable(),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::onlyTheirBranches($query)),
                SelectFilter::make('sold_by')->label(__('Sold by'))
                    ->native(false)
                    ->relationship('soldBy', 'id', fn (Builder $query): Builder => $query->with('user'))
                    ->getOptionLabelFromRecordUsing(fn ($record): string => (string) $record->user?->name),
                Tables::dateRange('sold', 'sold_on', __('Sold on')),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * The sales the staff member may see: at their branches.
     *
     * @return Builder<ShopSale>
     */
    public static function getEloquentQuery(): Builder
    {
        return ShopSale::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShopSales::route('/'),
            'view' => ViewShopSale::route('/{record}'),
        ];
    }

    public static function voidAction(): Action
    {
        return Action::make('void')->label(__('Void sale'))
            ->icon(Heroicon::OutlinedXCircle)
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (ShopSale $record): string => $record->invoice_id === null
                ? __('Sale :sale of :total is voided: its payment is voided and the products go back into stock.', ['sale' => $record->label(), 'total' => $record->total->format()])
                : __('Sale :sale of :total is voided: its invoice is cancelled and the products go back into stock. Only while nothing is paid on the invoice.', ['sale' => $record->label(), 'total' => $record->total->format()]))
            ->visible(fn (ShopSale $record): bool => Gate::allows('void', $record))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(500)->placeholder(__('Brought back unopened')),
            ])
            ->action(function (array $data, ShopSale $record, Action $action): void {
                try {
                    $record->void(app(CurrentStaff::class)->get(), (string) $data['reason']);
                } catch (ShopSaleRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Sale voided. The products are back in stock.'))->send();
            });
    }

    /**
     * "Cash", or "On invoice INV-7".
     */
    private static function howPaid(ShopSale $sale): string
    {
        if ($sale->invoice !== null) {
            return __('On invoice :invoice', ['invoice' => $sale->invoice->label()]);
        }

        $payment = $sale->payments->sortBy('id')->first();

        return $payment instanceof Payment ? Badges::label($payment->method) : '';
    }

    private static function statusOf(ShopSale $sale): string
    {
        return $sale->voided_at === null ? __('Sold') : __('Voided');
    }

    /**
     * "Receipt 12, 16 Dec 2026, Cash: 200.00 ETB", one line for each payment.
     *
     * @return list<string>
     */
    private static function paymentLinesOf(ShopSale $sale): array
    {
        return $sale->payments()->orderByDesc('id')->get()
            ->map(fn (Payment $payment): string => __('Receipt :receipt, :date, :method: :amount', [
                'receipt' => $payment->receipt_number,
                'date' => Dates::short($payment->paid_on),
                'method' => Badges::label($payment->method),
                'amount' => ($payment->type === PaymentType::Refund ? '−' : '').$payment->amount->format(),
            ]).($payment->voided_at === null ? '' : ' ('.__('voided').')'))
            ->values()
            ->all();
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

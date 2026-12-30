<?php

declare(strict_types=1);

namespace App\Filament\Staff\Resources\Invoices;

use App\Domains\Billing\Balances\MembershipBalance;
use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\InvoiceLine;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Filament\Staff\Actions\Refusals;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Staff\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\RepeatingInvoices\RepeatingInvoiceResource;
use App\Filament\Staff\Support\ActivityHistory;
use App\Filament\Staff\Support\Badges;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Tables;
use App\Filament\Staff\Support\TranslatesItsLabels;
use BackedEnum;
use Carbon\CarbonImmutable;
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
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Invoices raised to members (ADR 0071): each with its lines, what is paid
 * and owed, and its status. Staff limited to some branches see those raised
 * at theirs. Payments are taken from an invoice's page.
 */
class InvoiceResource extends Resource
{
    use TranslatesItsLabels;

    protected static ?string $model = Invoice::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Money;

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'number';

    /**
     * The current page's balances, keyed by invoice id.
     *
     * @var array{key: string, balances: array<int, MembershipBalance>}|null
     */
    private static ?array $page = null;

    public static function getModelLabel(): string
    {
        return __('invoice');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Invoices');
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof Invoice ? $record->label() : __('Invoice');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('At a glance'))
                    ->icon(Heroicon::OutlinedSparkles)
                    ->schema([
                        Grid::make(['default' => 2, 'lg' => 5])->schema([
                            TextEntry::make('status')->label(__('Status'))
                                ->badge()
                                ->state(fn (Invoice $record): InvoiceStatus => $record->statusWith(self::balanceOf($record)))
                                ->formatStateUsing(fn (InvoiceStatus $state): string => Badges::label($state))
                                ->color(fn (InvoiceStatus $state): string => Badges::color($state))
                                ->icon(fn (InvoiceStatus $state): ?Heroicon => Badges::icon($state)),
                            TextEntry::make('total')->label(__('Total'))
                                ->state(fn (Invoice $record): string => $record->total->format())
                                ->weight(FontWeight::Bold),
                            TextEntry::make('amount_paid')->label(__('Paid'))
                                ->state(fn (Invoice $record): string => self::balanceOf($record)->amountPaid->format())
                                ->color('success')
                                ->weight(FontWeight::Bold),
                            TextEntry::make('balance_due')->label(__('Still owed'))
                                ->state(fn (Invoice $record): string => self::balanceOf($record)->balanceDue->format())
                                ->color(fn (Invoice $record): string => self::balanceOf($record)->balanceDue->isPositive() ? 'danger' : 'gray')
                                ->weight(FontWeight::Bold),
                            TextEntry::make('due_on')->label(__('Due by'))
                                ->state(fn (Invoice $record): string => $record->due_on === null ? __('No due date') : Dates::long($record->due_on))
                                ->color(fn (Invoice $record): string => $record->isOverdueWith(self::balanceOf($record), self::today()) ? 'danger' : 'gray')
                                ->helperText(fn (Invoice $record): ?string => $record->isOverdueWith(self::balanceOf($record), self::today()) ? __('Overdue') : null),
                        ]),
                    ]),
                Section::make(__('Invoice'))
                    ->icon(Heroicon::OutlinedDocumentText)
                    ->columns(['default' => 1, 'md' => 3])
                    ->schema([
                        TextEntry::make('member.full_name')
                            ->label(__('Member'))
                            ->weight(FontWeight::SemiBold)
                            ->url(fn (Invoice $record): ?string => MemberResource::canView($record->member) ? MemberResource::getUrl('view', ['record' => $record->member_id]) : null),
                        TextEntry::make('number')->label(__('Number'))
                            ->state(fn (Invoice $record): string => $record->label())
                            ->badge()
                            ->color('primary'),
                        TextEntry::make('branch.name')->label(__('Branch'))->badge()->color('gray'),
                        TextEntry::make('raised')->label(__('Raised'))
                            ->state(fn (Invoice $record): string => $record->issued_by_staff_id === null
                                ? __(':date, by itself', ['date' => Dates::long($record->issued_on)])
                                : __(':date by :name', ['date' => Dates::long($record->issued_on), 'name' => (string) $record->issuedBy?->user?->name])),
                        TextEntry::make('repeats')->label(__('Repeats'))
                            ->visible(fn (Invoice $record): bool => $record->repeating_invoice_id !== null)
                            ->state(fn (Invoice $record): string => $record->repeatingInvoice === null ? '' : RepeatingInvoiceResource::describe($record->repeatingInvoice->frequency, $record->repeatingInvoice->day))
                            ->icon(Heroicon::OutlinedArrowPath)
                            ->url(fn (Invoice $record): string => RepeatingInvoiceResource::getUrl('index', ['filters' => ['member' => ['value' => $record->member_id], 'status' => ['value' => null]]])),
                        TextEntry::make('note')->label(__('Note'))->placeholder(__('No note'))->columnSpan(2),
                        TextEntry::make('cancel_reason')->label(__('Why it was cancelled'))
                            ->visible(fn (Invoice $record): bool => $record->cancelled_at !== null),
                    ]),
                Section::make(__('Lines'))
                    ->description(__('What the member is charged for.'))
                    ->icon(Heroicon::OutlinedListBullet)
                    ->schema([
                        RepeatableEntry::make('lines')
                            ->hiddenLabel()
                            ->columns(['default' => 2, 'md' => 4])
                            ->schema([
                                TextEntry::make('description')->label(__('What it is for'))
                                    ->weight(FontWeight::SemiBold)
                                    ->helperText(fn (InvoiceLine $record): ?string => $record->charge_id === null ? null : __('From the price list')),
                                TextEntry::make('quantity')->label(__('Quantity')),
                                TextEntry::make('unit_price')->label(__('Price each'))
                                    ->state(fn (InvoiceLine $record): string => $record->unit_price->format()),
                                TextEntry::make('amount')->label(__('Amount'))
                                    ->state(fn (InvoiceLine $record): string => $record->amount->format())
                                    ->weight(FontWeight::Bold),
                            ]),
                    ]),
                Section::make(__('Payments'))
                    ->description(__('Money taken on it, newest first.'))
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->schema([
                        TextEntry::make('payments_taken')
                            ->hiddenLabel()
                            ->state(fn (Invoice $record): array => self::paymentLinesOf($record))
                            ->placeholder(__('Nothing paid yet.'))
                            ->listWithLineBreaks()
                            ->bulleted(),
                    ]),
                ActivityHistory::section(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return Tables::standard($table, Heroicon::OutlinedDocumentText, __('No invoices here'), __('Raise an invoice from a member\'s page, or change the filters.'))
            ->defaultSort('number', 'desc')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['member', 'branch']))
            ->searchPlaceholder(__('Member name'))
            ->columns([
                TextColumn::make('number')->label(__('Number'))
                    ->formatStateUsing(fn (Invoice $record): string => $record->label())
                    ->weight(FontWeight::SemiBold)
                    ->sortable(),
                TextColumn::make('member.full_name')
                    ->label(__('Member'))
                    ->description(fn (Invoice $record): string => (string) $record->member->phone)
                    ->searchable(),
                Tables::badge('status')
                    ->state(fn (Invoice $record, HasTable $livewire): InvoiceStatus => $record->statusWith(self::pageBalanceOf($record, $livewire))),
                Tables::money('total', fn (Invoice $record) => $record->total),
                Tables::money('balance_due', fn (Invoice $record, HasTable $livewire) => self::pageBalanceOf($record, $livewire)->balanceDue, __('Owed'))
                    ->color(fn (Invoice $record, HasTable $livewire): string => self::pageBalanceOf($record, $livewire)->balanceDue->isPositive() ? 'danger' : 'gray'),
                TextColumn::make('issued_on')->label(__('Raised'))->formatStateUsing(Dates::asDate())->sortable(),
                TextColumn::make('due_on')->label(__('Due by'))
                    ->formatStateUsing(Dates::asDate())
                    ->placeholder(__('No due date'))
                    ->color(fn (Invoice $record, HasTable $livewire): string => $record->isOverdueWith(self::pageBalanceOf($record, $livewire), self::today()) ? 'danger' : 'gray')
                    ->sortable(),
                TextColumn::make('branch.name')->label(__('Branch'))->badge()->color('gray')->toggleable(),
                TextColumn::make('issuedBy.user.name')->label(__('Raised by'))->placeholder(__('By itself'))->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label(__('Status'))
                    ->native(false)
                    ->options(Badges::options(InvoiceStatus::class))
                    ->query(fn (Builder $query, array $data): Builder => self::withStatus($query, $data['value'] ?? null)),
                Filter::make('overdue')->label(__('Overdue'))
                    ->toggle()
                    ->query(fn (Builder $query): Builder => self::overdue($query)),
                SelectFilter::make('member')->label(__('Member'))
                    ->native(false)
                    ->relationship('member', 'full_name')
                    ->searchable(),
                SelectFilter::make('branch')->label(__('Branch'))
                    ->native(false)
                    ->relationship('branch', 'name', fn (Builder $query): Builder => self::onlyTheirBranches($query)),
                SelectFilter::make('raised_by')->label(__('Raised by'))
                    ->native(false)
                    ->relationship('issuedBy', 'id', fn (Builder $query): Builder => $query->with('user'))
                    ->getOptionLabelFromRecordUsing(fn ($record): string => (string) $record->user?->name),
                SelectFilter::make('repeating')->label(__('Repeat'))
                    ->native(false)
                    ->options(fn (): array => self::repeatOptions())
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null) ? $query->where('repeating_invoice_id', (int) $data['value']) : $query),
                Tables::dateRange('raised', 'issued_on', __('Raised')),
                Tables::dateRange('due', 'due_on', __('Due by')),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * The invoices the staff member may see: raised at their branches.
     *
     * @return Builder<Invoice>
     */
    public static function getEloquentQuery(): Builder
    {
        return Invoice::query()->seenBy(app(CurrentStaff::class)->get());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListInvoices::route('/'),
            'view' => ViewInvoice::route('/{record}'),
        ];
    }

    public static function cancelAction(): Action
    {
        return Action::make('cancel')->label(__('Cancel invoice'))
            ->icon(Heroicon::OutlinedXCircle)
            ->modalIcon(Heroicon::OutlinedXCircle)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (Invoice $record): string => __('Invoice :invoice of :total is cancelled and nothing more is owed on it. Only while nothing is paid on it: void its payments first.', ['invoice' => $record->label(), 'total' => $record->total->format()]))
            ->visible(fn (Invoice $record): bool => $record->cancelled_at === null && Gate::allows('cancel', $record))
            ->schema([
                Textarea::make('reason')->label(__('Reason'))->required()->maxLength(500)->placeholder(__('Raised to the wrong member')),
            ])
            ->action(function (array $data, Invoice $record, Action $action): void {
                try {
                    $record->cancel(app(CurrentStaff::class)->get(), (string) $data['reason']);
                } catch (InvoiceRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()->title(__('Invoice cancelled.'))->send();
            });
    }

    /**
     * "Receipt 12, 16 Dec 2026, Cash: 200.00 ETB", one line for each payment.
     *
     * @return list<string>
     */
    private static function paymentLinesOf(Invoice $invoice): array
    {
        return $invoice->payments()->orderByDesc('id')->get()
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
     * What is paid and owed on the invoice.
     */
    private static function balanceOf(Invoice $invoice): MembershipBalance
    {
        if (! $invoice->relationLoaded('balance')) {
            $invoice->setRelation('balance', Payment::balanceOf($invoice));
        }

        /** @var MembershipBalance */
        return $invoice->getRelation('balance');
    }

    /**
     * The balance of an invoice in the list, from one query for the page.
     */
    private static function pageBalanceOf(Invoice $invoice, HasTable $livewire): MembershipBalance
    {
        $invoices = array_values(array_filter(Tables::pageRecords($livewire), fn ($record): bool => $record instanceof Invoice));
        $key = implode(',', array_map(fn (Invoice $invoice): int => $invoice->id, $invoices));

        if (self::$page === null || self::$page['key'] !== $key) {
            self::$page = ['key' => $key, 'balances' => Payment::balancesOfInvoices($invoices)];
        }

        return self::$page['balances'][$invoice->id] ?? self::balanceOf($invoice);
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private static function withStatus(Builder $query, mixed $status): Builder
    {
        $status = InvoiceStatus::tryFrom((string) $status);

        return $status === null ? $query : $query->withStatus($status);
    }

    /**
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    private static function overdue(Builder $query): Builder
    {
        return $query->overdueOn(self::today());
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

    /**
     * The repeats the staff member sees, by member and what they are for.
     *
     * @return array<int, string>
     */
    private static function repeatOptions(): array
    {
        return RepeatingInvoice::query()->seenBy(app(CurrentStaff::class)->get())->with('member')->orderBy('id')->get()
            ->mapWithKeys(fn (RepeatingInvoice $repeating): array => [$repeating->id => "{$repeating->member->full_name}: {$repeating->total->format()}, ".RepeatingInvoiceResource::describe($repeating->frequency, $repeating->day)])
            ->all();
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

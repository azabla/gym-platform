<?php

declare(strict_types=1);

namespace App\Filament\Staff\Actions;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Exceptions\PaymentRefused;
use App\Domains\Billing\Exceptions\ShopSaleRefused;
use App\Domains\Billing\Exceptions\StockRefused;
use App\Domains\Billing\Models\Payment;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\ShopSales\ShopSaleResource;
use App\Filament\Staff\Support\Dates;
use App\Filament\Staff\Support\Forms\DatePicker;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Sell shop products at the desk (ADR 0073): at a branch, to a member or a
 * walk-in, paid at once by a desk method or, for a member, put on an
 * invoice to pay later. From the Shop sales list, or a member's page with
 * the member chosen.
 */
class SellProductsAction extends Action
{
    /** The "how" choice that puts the sale on an invoice. */
    private const ON_INVOICE = 'invoice';

    public static function getDefaultName(): ?string
    {
        return 'sellProducts';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label(__('Sell products'))
            ->icon(Heroicon::OutlinedShoppingBag)
            ->modalIcon(Heroicon::OutlinedShoppingBag)
            ->modalWidth(Width::FourExtraLarge)
            ->color('gray')
            ->modalDescription(fn ($record): string => $record instanceof Member
                ? __('Sell :name products from the shop, paid now or on an invoice to pay later. The stock at the branch goes down.', ['name' => $record->full_name])
                : __('Sell products from the shop to a member or a walk-in. The stock at the branch goes down.'))
            ->visible(fn ($record): bool => Gate::allows('create', ShopSale::class) && Product::query()->exists() && ! ($record instanceof Member && $record->trashed()))
            ->schema(fn ($record): array => [
                Section::make(__('What they buy'))
                    ->description(__('Each product with how many are left at the branch.'))
                    ->icon(Heroicon::OutlinedListBullet)
                    ->schema([
                        Select::make('branch_id')->label(__('Branch'))
                            ->required()
                            ->native(false)
                            ->live()
                            ->options(fn (): array => self::staff()->branchesWorkedAt()->pluck('name', 'id')->all())
                            ->default(fn (): ?int => $record instanceof Member && $record->homeBranch !== null && self::staff()->worksAt($record->homeBranch) ? $record->home_branch_id : MemberResource::onlyBranchWorkedAt()),
                        Repeater::make('lines')->label(__('Products'))
                            ->addActionLabel(__('Add a product'))
                            ->columns(['default' => 1, 'md' => 3])
                            ->minItems(1)
                            ->maxItems(ShopSale::MOST_LINES)
                            ->defaultItems(1)
                            ->reorderable(false)
                            ->live()
                            ->schema([
                                Select::make('product_id')->label(__('Product'))
                                    ->required()
                                    ->native(false)
                                    ->searchable()
                                    ->live()
                                    ->options(fn (Get $get): array => self::productOptions($get('../../branch_id')))
                                    ->columnSpan(2),
                                TextInput::make('quantity')->label(__('How many'))
                                    ->required()
                                    ->integer()
                                    ->minValue(1)
                                    ->maxValue(StockMovement::MOST_QUANTITY)
                                    ->default(1)
                                    ->live(onBlur: true),
                            ]),
                    ]),
                Section::make(__('Payment'))
                    ->description(__('Paid now, or for a member on an invoice to pay later.'))
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->schema([
                        Select::make('member_id')->label(__('Member'))
                            ->visible(! $record instanceof Member)
                            ->placeholder(__('Walk-in'))
                            ->helperText(__('Leave it empty for a walk-in.'))
                            ->searchable()
                            ->live()
                            ->getSearchResultsUsing(fn (string $search): array => Member::query()->search($search)->limit(20)->get()
                                ->mapWithKeys(fn (Member $member): array => [$member->id => "{$member->full_name} · {$member->phone}"])->all())
                            ->getOptionLabelUsing(fn (mixed $value): ?string => Member::query()->find($value)?->full_name),
                        Grid::make(['default' => 1, 'md' => 2])->schema([
                            Select::make('how')->label(__('How it is paid'))
                                ->required()
                                ->native(false)
                                ->live()
                                ->options(fn (Get $get): array => self::howOptions($record instanceof Member || filled($get('member_id')))),
                            TextInput::make('reference')
                                ->label(__('Transaction number'))
                                ->placeholder(__('From the SMS or the bank slip, such as CJ12ABC34D'))
                                ->prefixIcon(Heroicon::OutlinedHashtag)
                                ->visible(fn (Get $get): bool => PaymentMethod::tryFrom((string) $get('how'))?->hasReference() ?? false)
                                ->required()
                                ->maxLength(100)
                                ->rules(fn (Get $get): array => [self::notRecordedAlready(PaymentMethod::tryFrom((string) $get('how')))]),
                            DatePicker::make('due_on')->hint(Dates::otherCalendarHint())
                                ->label(__('Due by'))
                                ->native(false)
                                ->displayFormat('j M Y')
                                ->minDate(self::today()->toDateString())
                                ->visible(fn (Get $get): bool => $get('how') === self::ON_INVOICE)
                                ->helperText(__('Leave it empty for no due date.')),
                        ]),
                        TextEntry::make('total')
                            ->hiddenLabel()
                            ->icon(Heroicon::OutlinedInformationCircle)
                            ->color('gray')
                            ->state(fn (Get $get): string => self::summaryOf($get('lines'))),
                    ]),
            ])
            ->action(function (array $data, $record, Action $action): void {
                $member = $record instanceof Member ? $record : (filled($data['member_id'] ?? null) ? Member::query()->findOrFail((int) $data['member_id']) : null);
                $branch = Branch::query()->findOrFail((int) $data['branch_id']);
                $lines = self::linesFrom($data['lines'] ?? []);

                try {
                    if ($data['how'] === self::ON_INVOICE) {
                        if ($member === null) {
                            throw ShopSaleRefused::invoiceForAWalkIn();
                        }

                        $sale = ShopSale::sellOnInvoice(self::staff(), $branch, $member, $lines, filled($data['due_on'] ?? null) ? CarbonImmutable::parse((string) $data['due_on']) : null);
                    } else {
                        $reference = filled($data['reference'] ?? null) ? Payment::tidyReference((string) $data['reference']) : null;
                        $sale = ShopSale::sell(self::staff(), $branch, $member, $lines, PaymentMethod::from((string) $data['how']), $reference);
                    }
                } catch (ShopSaleRefused|StockRefused|InvoiceRefused|PaymentRefused $refusal) {
                    Refusals::halt($action, $refusal);
                }

                Notification::make()->success()
                    ->title(__('Sale :sale of :total recorded.', ['sale' => $sale->label(), 'total' => $sale->total->format()]))
                    ->body($sale->invoice_id === null ? null : __('It is on an invoice for :name to pay later.', ['name' => (string) $member?->full_name]))
                    ->send();

                $action->redirect(ShopSaleResource::getUrl('view', ['record' => $sale]));
            });
    }

    /**
     * Each product: "Water 500 ml · 25.00 ETB · 22 left", at the branch once
     * one is chosen.
     *
     * @return array<int, string>
     */
    private static function productOptions(mixed $branchId): array
    {
        $levels = is_numeric($branchId) ? StockMovement::levels([(int) $branchId]) : null;

        return Product::query()->orderBy('name')->get()
            ->mapWithKeys(fn (Product $product): array => [$product->id => $levels === null
                ? "{$product->name} · {$product->price->format()}"
                : "{$product->name} · {$product->price->format()} · ".trans_choice('{0} none left|[1,*] :count left', $levels[$product->id][(int) $branchId] ?? 0)])
            ->all();
    }

    /**
     * The desk's methods, and for a member putting it on an invoice.
     *
     * @return array<string, string>
     */
    private static function howOptions(bool $forAMember): array
    {
        $options = collect(PaymentMethod::forTheDesk())
            ->mapWithKeys(fn (PaymentMethod $method): array => [$method->value => __($method->label())])
            ->all();

        return $forAMember && app(Packages::class)->includes(Feature::Invoices) ? [...$options, self::ON_INVOICE => __('On an invoice, to pay later')] : $options;
    }

    /**
     * The form's lines as ShopSale::sell() takes them.
     *
     * @param  array<array-key, mixed>  $lines
     * @return list<array{product: Product, quantity: int}>
     */
    private static function linesFrom(array $lines): array
    {
        $sold = [];

        foreach (array_filter($lines, 'is_array') as $line) {
            $sold[] = ['product' => Product::query()->withTrashed()->findOrFail((int) $line['product_id']), 'quantity' => (int) $line['quantity']];
        }

        return $sold;
    }

    /**
     * "Total 170.00 ETB, 3 items", as the lines are filled in.
     */
    private static function summaryOf(mixed $lines): string
    {
        $lines = is_array($lines) ? array_filter($lines, fn (mixed $line): bool => is_array($line) && is_numeric($line['product_id'] ?? null) && (int) ($line['quantity'] ?? 0) > 0) : [];
        $prices = Product::query()->whereKey(array_map(fn (array $line): int => (int) $line['product_id'], $lines))->get()->keyBy('id');
        $total = Money::zero();
        $items = 0;

        foreach ($lines as $line) {
            $product = $prices->get((int) $line['product_id']);

            if ($product instanceof Product) {
                $total = $total->add($product->price->multiply((int) $line['quantity']));
                $items += (int) $line['quantity'];
            }
        }

        return $items === 0
            ? __('Add a product to see the total.')
            : trans_choice('{1} Total :total, 1 item|[2,*] Total :total, :count items', $items, ['total' => $total->format()]);
    }

    private static function notRecordedAlready(?PaymentMethod $method): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($method): void {
            $payment = $method !== null && is_string($value) ? Payment::recordedWithReference($method, $value) : null;

            if ($payment !== null) {
                $fail(__('This transaction number is already recorded, on receipt :receipt.', ['receipt' => $payment->receipt_number]));
            }
        };
    }

    private static function staff(): Staff
    {
        return app(CurrentStaff::class)->get();
    }

    private static function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }
}

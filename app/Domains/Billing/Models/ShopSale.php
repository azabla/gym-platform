<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Exceptions\ShopSaleRefused;
use App\Domains\Billing\Exceptions\StockRefused;
use App\Domains\Billing\Policies\ShopSalePolicy;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ShopSaleFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * A sale at the desk shop (ADR 0073): products sold at a branch to a member
 * or a walk-in (no member), numbered per gym (SALE-1, SALE-2, …), its total
 * fixed when sold. It takes the stock out and is paid in full at once
 * through Payment::receive(), so the receipt, takings, Daily closing and
 * the cash count include it, or, for a member, put on an invoice to pay
 * later. Voiding it voids its payment or cancels its invoice, and puts the
 * stock back.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $number
 * @property int $branch_id
 * @property int|null $member_id
 * @property int|null $invoice_id
 * @property int $sold_by_staff_id
 * @property CarbonImmutable $sold_on
 * @property Money $total
 * @property CarbonImmutable|null $voided_at
 * @property int|null $voided_by_staff_id
 * @property string|null $void_reason
 */
#[UseFactory(ShopSaleFactory::class)]
#[UsePolicy(ShopSalePolicy::class)]
class ShopSale extends Model
{
    /** @use HasFactory<ShopSaleFactory> */
    use BelongsToOrganization, HasFactory;

    /** The most lines one sale has. */
    public const MOST_LINES = 30;

    /**
     * Sell the products at a branch the staff member works at, to the member
     * or a walk-in, paid in full now by a desk method. Each product is taken
     * at its price now, its lines merged; the sale is refused when the
     * branch hasn't enough of one.
     *
     * @param  list<array{product: Product, quantity: int}>  $lines
     *
     * @throws ShopSaleRefused|StockRefused
     */
    public static function sell(Staff $by, Branch $branch, ?Member $member, array $lines, PaymentMethod $method, ?string $reference = null): self
    {
        if (! in_array($method, PaymentMethod::forTheDesk(), true)) {
            throw ShopSaleRefused::notForTheDesk();
        }

        return self::record($by, $branch, $member, $lines, function (self $sale, Organization $gym) use ($by, $branch, $method, $reference): void {
            Payment::receive($sale, $sale->total, $method, $reference, $branch, $gym->today(), $by);
        });
    }

    /**
     * Sell the products to the member to pay later: an invoice (ADR 0071)
     * with the same lines is raised, the member told, and it is paid,
     * reminded and linked like any invoice. Its lines hold at most 99 each.
     *
     * @param  list<array{product: Product, quantity: int}>  $lines
     *
     * @throws ShopSaleRefused|StockRefused|InvoiceRefused
     */
    public static function sellOnInvoice(Staff $by, Branch $branch, Member $member, array $lines, ?CarbonImmutable $dueOn = null): self
    {
        app(Packages::class)->require(Feature::Invoices);

        foreach (self::merged($lines) as $line) {
            if ($line['quantity'] > Invoice::MOST_QUANTITY) {
                throw InvoiceRefused::lineQuantity();
            }
        }

        return self::record($by, $branch, $member, $lines, function (self $sale) use ($by, $branch, $member, $dueOn): void {
            $invoice = Invoice::raise($by, $member, $branch, $sale->lines()->get()->map(fn (ShopSaleLine $line): array => [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unit_price' => $line->unit_price,
            ])->all(), $dueOn);

            $sale->forceFill(['invoice_id' => $invoice->id])->save();
        });
    }

    /**
     * The sale with its lines, the stock taken out and the log line; then
     * how it is paid.
     *
     * @param  list<array{product: Product, quantity: int}>  $lines
     * @param  callable(self, Organization): void  $pay
     *
     * @throws ShopSaleRefused|StockRefused
     */
    private static function record(Staff $by, Branch $branch, ?Member $member, array $lines, callable $pay): self
    {
        $lines = self::merged($lines);
        $refusal = match (true) {
            ! $by->worksAt($branch) => StockRefused::notTheirBranch(),
            $member !== null && $member->trashed() => ShopSaleRefused::memberArchived(),
            $lines === [] => ShopSaleRefused::noLines(),
            default => null,
        };

        foreach ($refusal === null ? $lines : [] as $line) {
            $refusal ??= match (true) {
                $line['quantity'] < 1 || $line['quantity'] > StockMovement::MOST_QUANTITY => StockRefused::quantity(),
                $line['product']->trashed() => StockRefused::productArchived($line['product']->name),
                default => null,
            };
        }

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($by, $branch, $member, $lines, $pay): self {
            StockMovement::lockProducts(array_map(fn (array $line): int => $line['product']->id, $lines));

            foreach ($lines as $line) {
                $left = StockMovement::levelOf($line['product'], $branch);

                if ($left < $line['quantity']) {
                    throw StockRefused::notEnough($line['product']->name, max(0, $left), $branch->name);
                }
            }

            $gym = Organization::query()->findOrFail($by->organization_id);
            $total = array_reduce($lines, fn (Money $total, array $line): Money => $total->add($line['product']->price->multiply($line['quantity'])), Money::zero());

            $sale = new self;
            $sale->forceFill([
                'organization_id' => $gym->id,
                'number' => self::nextNumber($gym->id),
                'branch_id' => $branch->id,
                'member_id' => $member?->id,
                'sold_by_staff_id' => $by->id,
                'sold_on' => $gym->today()->toDateString(),
                'total' => $total,
            ])->save();

            foreach ($lines as $line) {
                $product = $line['product'];
                $saleLine = new ShopSaleLine;
                $saleLine->forceFill([
                    'organization_id' => $gym->id,
                    'shop_sale_id' => $sale->id,
                    'product_id' => $product->id,
                    'description' => $product->name,
                    'quantity' => $line['quantity'],
                    'unit_price' => $product->price,
                    'amount' => $product->price->multiply($line['quantity']),
                    'unit_cost_minor' => $product->cost_minor,
                ])->save();

                self::moveStock($sale, $product, $branch, StockMovement::SALE, -$line['quantity'], $by);
            }

            $pay($sale, $gym);

            Activity::record(ActivityAction::ShopSaleRecorded, $sale, $by, $branch->id, [
                'sale' => $sale->label(),
                'total' => $total,
                'member' => (string) $member?->full_name,
                'items' => array_sum(array_map(fn (array $line): int => $line['quantity'], $lines)),
                'invoice' => $sale->invoice_id === null ? '' : 'INV-'.Invoice::query()->whereKey($sale->invoice_id)->value('number'),
            ]);

            return $sale;
        });
    }

    /**
     * Void the sale, sold by mistake or brought back, with the reason: its
     * payments are voided, or its invoice cancelled while nothing is paid on
     * it, and the stock goes back to the branch. Logged and flagged.
     *
     * @throws ShopSaleRefused
     */
    public function void(Staff $by, string $reason): void
    {
        DB::transaction(function () use ($by, $reason): void {
            $sale = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();

            if ($sale->voided_at !== null) {
                throw ShopSaleRefused::alreadyVoided();
            }

            $invoice = $this->invoice_id === null ? null : Invoice::query()->findOrFail($this->invoice_id);

            if ($invoice !== null && Payment::query()->where('invoice_id', $invoice->id)->whereNull('voided_at')->exists()) {
                throw ShopSaleRefused::invoicePaid($invoice->label());
            }

            $this->forceFill(['voided_at' => CarbonImmutable::now(), 'voided_by_staff_id' => $by->id, 'void_reason' => trim($reason)])->save();

            foreach ($this->payments()->counted()->orderByDesc('id')->get() as $payment) {
                $payment->void($by, $reason);
            }

            $invoice?->cancel($by, $reason);

            $branch = Branch::query()->findOrFail($this->branch_id);
            StockMovement::lockProducts($this->lines()->pluck('product_id')->map(fn (mixed $id): int => (int) $id)->all());

            foreach ($this->lines()->with('product')->get() as $line) {
                self::moveStock($this, $line->product, $branch, StockMovement::SALE_VOIDED, $line->quantity, $by);
            }

            Activity::record(ActivityAction::ShopSaleVoided, $this, $by, $this->branch_id, [
                'sale' => $this->label(),
                'total' => $this->total,
                'reason' => $reason,
            ], flagged: true);
        });
    }

    /**
     * SALE-7.
     */
    public function label(): string
    {
        return "SALE-{$this->number}";
    }

    /**
     * Sales at the staff member's branches.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();
        $query->when($branchIds !== null, fn (Builder $query): Builder => $query->whereIn('branch_id', (array) $branchIds));
    }

    /**
     * Sales at the branches, or every one when null.
     *
     * @param  Builder<self>  $query
     * @param  list<int>|null  $branchIds
     */
    #[Scope]
    protected function atBranches(Builder $query, ?array $branchIds): void
    {
        if ($branchIds !== null) {
            $query->whereIn('branch_id', $branchIds);
        }
    }

    /** @return HasMany<ShopSaleLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ShopSaleLine::class)->orderBy('id');
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function soldBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'sold_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function voidedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'voided_by_staff_id')->withTrashed();
    }

    /**
     * The lines with each product once, quantities added up.
     *
     * @param  list<array{product: Product, quantity: int}>  $lines
     * @return list<array{product: Product, quantity: int}>
     */
    private static function merged(array $lines): array
    {
        $merged = [];

        foreach ($lines as $line) {
            $id = $line['product']->id;
            $merged[$id] = ['product' => $line['product'], 'quantity' => ($merged[$id]['quantity'] ?? 0) + $line['quantity']];
        }

        return array_values($merged);
    }

    private static function moveStock(self $sale, Product $product, Branch $branch, string $kind, int $change, Staff $by): void
    {
        StockMovement::move($product, $branch, $kind, $change, $by, sale: $sale);
    }

    private static function nextNumber(int $organizationId): int
    {
        return (int) DB::scalar(
            'INSERT INTO shop_sale_counters (organization_id, last_number) VALUES (?, 1)
            ON CONFLICT (organization_id) DO UPDATE SET last_number = shop_sale_counters.last_number + 1
            RETURNING last_number',
            [$organizationId],
            useReadPdo: false,
        );
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'sold_on' => 'immutable_date',
            'total' => AsMoney::class.':total_minor,currency',
            'voided_at' => 'immutable_datetime',
        ];
    }
}

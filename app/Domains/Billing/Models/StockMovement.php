<?php

declare(strict_types=1);

namespace App\Domains\Billing\Models;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Exceptions\StockRefused;
use App\Domains\Billing\Policies\StockMovementPolicy;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One change to a product's stock at a branch (ADR 0073): a delivery in, a
 * sale out, a voided sale back, or a count's difference. A branch's level
 * of a product is the sum of its changes. Deliveries and counts lock the
 * product, as sales do, so a level is never read while another changes it.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $product_id
 * @property int $branch_id
 * @property string $kind
 * @property int $change
 * @property int|null $counted
 * @property int|null $staff_id
 * @property int|null $shop_sale_id
 * @property string|null $note
 * @property CarbonImmutable $moved_at
 */
#[UsePolicy(StockMovementPolicy::class)]
class StockMovement extends Model
{
    use BelongsToOrganization;

    public const DELIVERY = 'delivery';

    public const SALE = 'sale';

    public const SALE_VOIDED = 'sale_voided';

    public const COUNT = 'count';

    /** The most of one product a delivery or a sale line takes. */
    public const MOST_QUANTITY = 9999;

    public const UPDATED_AT = null;

    /**
     * Record a delivery at a branch the staff member works at: each product
     * and how many came.
     *
     * @param  list<array{product: Product, quantity: int}>  $lines
     * @return list<self>
     *
     * @throws StockRefused
     */
    public static function receive(Staff $by, Branch $branch, array $lines, ?string $note = null): array
    {
        $refusal = match (true) {
            ! $by->worksAt($branch) => StockRefused::notTheirBranch(),
            $lines === [] => StockRefused::nothingReceived(),
            default => null,
        };

        foreach ($refusal === null ? $lines : [] as $line) {
            $refusal ??= match (true) {
                $line['quantity'] < 1 || $line['quantity'] > self::MOST_QUANTITY => StockRefused::quantity(),
                $line['product']->trashed() => StockRefused::productArchived($line['product']->name),
                default => null,
            };
        }

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($by, $branch, $lines, $note): array {
            self::lockProducts(array_map(fn (array $line): int => $line['product']->id, $lines));

            return array_map(fn (array $line): self => self::move($line['product'], $branch, self::DELIVERY, $line['quantity'], $by, $note), $lines);
        });
    }

    /**
     * Record a count of a product at a branch the staff member works at: the
     * difference from the level is the change, logged in the money log and
     * flagged when stock is missing.
     *
     * @throws StockRefused
     */
    public static function count(Staff $by, Branch $branch, Product $product, int $counted, ?string $note = null): self
    {
        $refusal = match (true) {
            ! $by->worksAt($branch) => StockRefused::notTheirBranch(),
            $counted < 0 => StockRefused::countedBelowZero(),
            default => null,
        };

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($by, $branch, $product, $counted, $note): self {
            self::lockProducts([$product->id]);
            $level = self::levelOf($product, $branch);
            $movement = self::move($product, $branch, self::COUNT, $counted - $level, $by, $note, $counted);

            Activity::record(ActivityAction::StockCounted, $movement, $by, $branch->id, [
                'product' => $product->name,
                'branch' => $branch->name,
                'counted' => $counted,
                'expected' => $level,
                'note' => (string) $movement->note,
            ], flagged: $counted < $level);

            return $movement;
        });
    }

    /**
     * How many of the product the branch has.
     */
    public static function levelOf(Product $product, Branch $branch): int
    {
        return (int) self::query()->where('product_id', $product->id)->where('branch_id', $branch->id)->sum('change');
    }

    /**
     * Each product's level at each of the branches (every branch when null),
     * keyed by product id then branch id; a product never moved at a branch
     * isn't there.
     *
     * @param  list<int>|null  $branchIds
     * @return array<int, array<int, int>>
     */
    public static function levels(?array $branchIds): array
    {
        $levels = [];

        foreach (self::query()->atBranches($branchIds)->groupBy('product_id', 'branch_id')->orderBy('product_id')->orderBy('branch_id')->selectRaw('product_id, branch_id, SUM(change) AS level')->toBase()->get() as $row) {
            $levels[(int) $row->product_id][(int) $row->branch_id] = (int) $row->level;
        }

        return $levels;
    }

    /**
     * The products (not archived) running low at any of the branches (every
     * branch when null) that stock them, or never stocked at any of them.
     *
     * @param  list<int>|null  $branchIds
     * @return list<int>
     */
    public static function runningLow(?array $branchIds): array
    {
        $levels = self::levels($branchIds);
        $low = [];

        foreach (Product::query()->orderBy('id')->get(['id', 'low_stock_at']) as $product) {
            $atBranches = $levels[$product->id] ?? [];

            if ($atBranches === [] || array_filter($atBranches, fn (int $level): bool => $product->isLowAt($level)) !== []) {
                $low[] = $product->id;
            }
        }

        return $low;
    }

    /**
     * Lock the products' rows, in id order, while their stock changes.
     *
     * @param  list<int>  $productIds
     */
    public static function lockProducts(array $productIds): void
    {
        Product::query()->withTrashed()->whereKey($productIds)->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Write one change; callers lock the product first.
     */
    public static function move(Product $product, Branch $branch, string $kind, int $change, ?Staff $by, ?string $note = null, ?int $counted = null, ?ShopSale $sale = null): self
    {
        $movement = new self;
        $movement->forceFill([
            'organization_id' => $product->organization_id,
            'product_id' => $product->id,
            'branch_id' => $branch->id,
            'kind' => $kind,
            'change' => $change,
            'counted' => $counted,
            'staff_id' => $by?->getKey(),
            'shop_sale_id' => $sale?->id,
            'note' => filled($note) ? trim((string) $note) : null,
            'moved_at' => CarbonImmutable::now(),
        ])->save();

        return $movement;
    }

    /**
     * Changes at the branches, or every one when null.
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

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /** @return BelongsTo<Branch, $this> */
    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /** @return BelongsTo<ShopSale, $this> */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(ShopSale::class, 'shop_sale_id');
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'change' => 'integer',
            'counted' => 'integer',
            'moved_at' => 'immutable_datetime',
        ];
    }
}

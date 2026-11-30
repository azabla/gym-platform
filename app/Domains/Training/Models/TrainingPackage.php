<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Policies\TrainingPackagePolicy;
use Carbon\CarbonImmutable;
use Database\Factories\TrainingPackageFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * Personal training a gym sells (ADR 0052): a number of sessions with a
 * trainer, used within so many days, at a price, such as "10 sessions in 60
 * days, 6,000 ETB". Archiving it (a soft delete) stops new sales; packs
 * already sold keep their own sessions, dates and price. Sold at every branch
 * of the gym, or only at chosen ones, as plans are.
 *
 * @property Money $price Stored in the price_minor and currency columns.
 */
#[Fillable(['name', 'description', 'sessions_count', 'valid_days', 'price'])]
#[UseFactory(TrainingPackageFactory::class)]
#[UsePolicy(TrainingPackagePolicy::class)]
class TrainingPackage extends Model
{
    /** @use HasFactory<TrainingPackageFactory> */
    use BelongsToOrganization, HasFactory, LogsMoneyChanges, SoftDeletes;

    /** The most sessions a package can hold. */
    public const MOST_SESSIONS = 200;

    /** The longest a package can be valid for. */
    public const MOST_DAYS = 366;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'available_at_all_branches' => true,
    ];

    /**
     * The branches this package is limited to. Ignored while it is sold at all branches.
     *
     * @return BelongsToMany<Branch, $this>
     */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    /**
     * Packages on sale at the branch: those sold at every branch, and
     * branch-only packages that include it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onSaleAt(Builder $query, int $branchId): void
    {
        $query->where(fn ($query) => $query
            ->where('available_at_all_branches', true)
            ->orWhereHas('branches', fn ($branches) => $branches->whereKey($branchId)));
    }

    /**
     * The gym's package that already has the name, ignoring capitals, if any.
     */
    public static function nameTakenBy(string $name, ?self $ignoring = null): ?self
    {
        return static::query()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($ignoring !== null, fn (Builder $query) => $query->whereKeyNot($ignoring?->getKey()))
            ->first();
    }

    /**
     * The ids of the branches the package is limited to, or null when it is
     * sold at every branch.
     *
     * @return list<int>|null
     */
    public function limitedToBranchIds(): ?array
    {
        return $this->available_at_all_branches ? null : array_map('intval', $this->branches()->pluck('branches.id')->all());
    }

    public function makeAvailableAtAllBranches(): void
    {
        DB::transaction(function (): void {
            $this->branches()->detach();
            $this->forceFill(['available_at_all_branches' => true])->save();
        });
    }

    public function makeAvailableOnlyAt(Branch ...$branches): void
    {
        DB::transaction(function () use ($branches): void {
            $this->forceFill(['available_at_all_branches' => false])->save();
            $this->branches()->syncWithPivotValues(
                array_map(fn (Branch $branch): int => $branch->getKey(), $branches),
                ['organization_id' => $this->organization_id],
            );
        });
    }

    /**
     * The last day a pack of this package starting on the given day can be
     * used, both days included: 60 days from 1 March runs through 29 April.
     */
    public function endsOnFor(CarbonImmutable $startsOn): CarbonImmutable
    {
        return $startsOn->addDays($this->valid_days - 1);
    }

    /**
     * What one session of the package costs, rounded down to the cent.
     */
    public function pricePerSession(): Money
    {
        return Money::ofMinor(intdiv($this->price->minor, $this->sessions_count), $this->price->currency);
    }

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::TrainingPackagePriced;
    }

    /**
     * A new package's price, or a change of price (ADR 0046).
     *
     * @return array<string, scalar|Money|CarbonImmutable|null>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged('price_minor')) {
            return null;
        }

        return [
            'package' => $this->name,
            'from' => $created ? null : Money::ofMinor((int) $this->getRawOriginal('price_minor'), $this->price->currency),
            'to' => $this->price,
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => AsMoney::class.':price_minor,currency',
            'sessions_count' => 'integer',
            'valid_days' => 'integer',
            'available_at_all_branches' => 'boolean',
        ];
    }
}

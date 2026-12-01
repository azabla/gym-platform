<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Classes\Policies\ClassPassTypePolicy;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ClassPassTypeFactory;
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
 * A class pass a gym sells (ADR 0057): a number of group classes, used within
 * so many days, at a price, such as "10 classes in 60 days, 1,500 ETB", or a
 * one-class drop-in. It covers every class type or only chosen ones, and is
 * sold at every branch or only chosen ones. Archiving it (a soft delete)
 * stops new sales; passes already sold keep their own classes, dates and
 * price.
 *
 * @property Money $price Stored in the price_minor and currency columns.
 */
#[Fillable(['name', 'description', 'classes_count', 'valid_days', 'price'])]
#[UseFactory(ClassPassTypeFactory::class)]
#[UsePolicy(ClassPassTypePolicy::class)]
class ClassPassType extends Model
{
    /** @use HasFactory<ClassPassTypeFactory> */
    use BelongsToOrganization, HasFactory, LogsMoneyChanges, SoftDeletes;

    /** The most classes a pass can hold. */
    public const MOST_CLASSES = 200;

    /** The longest a pass can be valid for. */
    public const MOST_DAYS = 366;

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'covers_every_class' => true,
        'available_at_all_branches' => true,
    ];

    /**
     * The class types this pass is limited to. Ignored while it covers every class.
     *
     * @return BelongsToMany<ClassType, $this>
     */
    public function classTypes(): BelongsToMany
    {
        return $this->belongsToMany(ClassType::class)->withTrashed();
    }

    /**
     * The branches this pass is limited to. Ignored while it is sold at all branches.
     *
     * @return BelongsToMany<Branch, $this>
     */
    public function branches(): BelongsToMany
    {
        return $this->belongsToMany(Branch::class);
    }

    /**
     * Pass types on sale at the branch: those sold at every branch, and
     * branch-only ones that include it.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function onSaleAt(Builder $query, int $branchId): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('available_at_all_branches', true)
            ->orWhereHas('branches', fn (Builder $branches) => $branches->whereKey($branchId)));
    }

    /**
     * The gym's pass type that already has the name, ignoring capitals, if any.
     */
    public static function nameTakenBy(string $name, ?self $ignoring = null): ?self
    {
        return static::query()
            ->whereRaw('lower(name) = lower(?)', [$name])
            ->when($ignoring !== null, fn (Builder $query) => $query->whereKeyNot($ignoring?->getKey()))
            ->first();
    }

    /**
     * The ids of the branches the pass is limited to, or null when it is sold
     * at every branch.
     *
     * @return list<int>|null
     */
    public function limitedToBranchIds(): ?array
    {
        return $this->available_at_all_branches ? null : array_map('intval', $this->branches()->pluck('branches.id')->all());
    }

    /**
     * The ids of the class types the pass is limited to, or null when it
     * covers every class.
     *
     * @return list<int>|null
     */
    public function limitedToClassTypeIds(): ?array
    {
        return $this->covers_every_class ? null : array_map('intval', $this->classTypes()->pluck('class_types.id')->all());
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

    public function coverEveryClass(): void
    {
        DB::transaction(function (): void {
            $this->classTypes()->detach();
            $this->forceFill(['covers_every_class' => true])->save();
        });
    }

    public function coverOnly(ClassType ...$classTypes): void
    {
        DB::transaction(function () use ($classTypes): void {
            $this->forceFill(['covers_every_class' => false])->save();
            $this->classTypes()->syncWithPivotValues(
                array_map(fn (ClassType $classType): int => $classType->getKey(), $classTypes),
                ['organization_id' => $this->organization_id],
            );
        });
    }

    /**
     * Whether a pass of this type may be used for the class type.
     */
    public function covers(int $classTypeId): bool
    {
        return $this->covers_every_class || $this->classTypes()->whereKey($classTypeId)->exists();
    }

    /**
     * The last day a pass of this type bought on the given day can be used,
     * both days included: 60 days from 1 March runs through 29 April.
     */
    public function endsOnFor(CarbonImmutable $startsOn): CarbonImmutable
    {
        return $startsOn->addDays($this->valid_days - 1);
    }

    /**
     * What one class of the pass costs, rounded down to the cent.
     */
    public function pricePerClass(): Money
    {
        return Money::ofMinor(intdiv($this->price->minor, $this->classes_count), $this->price->currency);
    }

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::ClassPassTypePriced;
    }

    /**
     * A new pass type's price, or a change of price (ADR 0046).
     *
     * @return array<string, scalar|Money|CarbonImmutable|null>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged('price_minor')) {
            return null;
        }

        return [
            'pass' => $this->name,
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
            'classes_count' => 'integer',
            'valid_days' => 'integer',
            'covers_every_class' => 'boolean',
            'available_at_all_branches' => 'boolean',
        ];
    }
}

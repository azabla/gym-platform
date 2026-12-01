<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Enums\ClassPassStatus;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Classes\Policies\ClassPassPolicy;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Discount\SalePrice;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\ClassPassFactory;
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
 * A class pass sold to a member (ADR 0057): so many group classes, at a
 * price, from the day it is sold for its type's days. It keeps the classes
 * and price it was sold with; which classes it covers, and the branches it
 * is used at, are its type's. The member pays for it like a membership,
 * through Billing's payments, and a cancelled pass owes nothing more.
 *
 * @property Money $price Stored in the price_minor and currency columns.
 * @property Money $list_price The price before any discount (list_price_minor and currency; ADR 0058).
 * @property int|null $list_price_minor Filled from the price when none is given.
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $classes_used Counted by withClassCounts().
 * @property int|null $classes_held Counted by withClassCounts().
 */
#[UseFactory(ClassPassFactory::class)]
#[UsePolicy(ClassPassPolicy::class)]
class ClassPass extends Model
{
    /** @use HasFactory<ClassPassFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * Sold at its list price unless a discount was recorded (ADR 0058).
     */
    protected static function booted(): void
    {
        static::creating(function (self $sold): void {
            $sold->list_price_minor ??= $sold->price_minor;
        });
    }

    /**
     * Sell a pass of the type to the member at the branch, from the gym's
     * today, at its price or the price given (a discount worked out by
     * Memberships' Pricing, or typed at the desk; ADR 0058). See
     * refusalToSell().
     *
     * @throws ClassRefused
     */
    public static function sell(Member $member, ClassPassType $passType, Branch $branch, Staff $soldBy, ?SalePrice $salePrice = null): self
    {
        $refusal = static::refusalToSell($member, $passType, $branch);

        if ($refusal !== null) {
            throw $refusal;
        }

        return self::record($member, $passType, $branch, $soldBy, $salePrice ?? SalePrice::full($passType->price));
    }

    /**
     * Why a pass of the type can't be sold to the member at the branch, or
     * null when it can: a member not archived, and a type on sale there.
     */
    public static function refusalToSell(Member $member, ClassPassType $passType, Branch $branch): ?ClassRefused
    {
        return match (true) {
            $member->trashed() => ClassRefused::memberArchived(),
            $passType->trashed() => ClassRefused::passTypeArchived(),
            ! ClassPassType::query()->whereKey($passType->id)->onSaleAt($branch->id)->exists() => ClassRefused::passTypeNotSoldAtBranch(),
            default => null,
        };
    }

    /**
     * Sell the pass type to the member who bought it in the app and paid for
     * it through Chapa (ADR 0057), from today, at the branch they chose. A
     * type archived since is still sold: they paid for it. Null when the
     * member has left; the money is then refunded.
     */
    public static function buyInApp(Member $member, ClassPassType $passType, Branch $branch, ?SalePrice $salePrice = null): ?self
    {
        return $member->trashed() ? null : self::record($member, $passType, $branch, null, $salePrice ?? SalePrice::full($passType->price));
    }

    private static function record(Member $member, ClassPassType $passType, Branch $branch, ?Staff $soldBy, SalePrice $salePrice): self
    {
        $today = Organization::query()->findOrFail($member->organization_id)->today();

        return DB::transaction(function () use ($member, $passType, $branch, $soldBy, $today, $salePrice): self {
            $pass = new self;
            $pass->organization()->associate($member->organization_id);
            $pass->member()->associate($member);
            $pass->passType()->associate($passType);
            $pass->branch()->associate($branch);
            $pass->soldBy()->associate($soldBy);
            $pass->sold_in_app = $soldBy === null;
            $pass->classes_count = $passType->classes_count;
            $pass->list_price = $salePrice->listPrice;
            $pass->price = $salePrice->price;
            $pass->discount_reason = $salePrice->isDiscounted() ? $salePrice->reason : null;
            $pass->promo_code_id = $salePrice->isDiscounted() ? $salePrice->promoCodeId : null;
            $pass->discount_group_id = $salePrice->isDiscounted() ? $salePrice->discountGroupId : null;
            $pass->starts_on = $today;
            $pass->ends_on = $passType->endsOnFor($today);
            $pass->save();

            Activity::record(ActivityAction::ClassPassSold, $pass, $soldBy, $branch->id, [
                'pass' => $passType->name,
                'classes' => $pass->classes_count,
                'price' => $pass->price,
                'starts_on' => $pass->starts_on,
                'ends_on' => $pass->ends_on,
                'in_app' => $soldBy === null,
                'discounted' => $salePrice->isDiscounted(),
                'list_price' => $salePrice->isDiscounted() ? $salePrice->listPrice : null,
                'discount_reason' => $salePrice->isDiscounted() ? $salePrice->reason : null,
            ]);

            return $pass;
        });
    }

    /**
     * Cancel the pass: it owes nothing more and is no longer used for
     * classes. Money paid can then be refunded through Billing.
     *
     * @throws ClassRefused
     */
    public function cancel(Staff $cancelledBy, string $reason): void
    {
        if ($this->cancelled_at !== null) {
            throw ClassRefused::passAlreadyCancelled();
        }

        DB::transaction(function () use ($cancelledBy, $reason): void {
            $this->cancelled_at = CarbonImmutable::now();
            $this->cancelledBy()->associate($cancelledBy);
            $this->cancel_reason = $reason;
            $this->save();

            Activity::record(ActivityAction::ClassPassCancelled, $this, $cancelledBy, $this->branch_id, [
                'pass' => $this->typeName(),
                'price' => $this->price,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * How many of its classes were used: came or didn't come.
     */
    public function classesUsed(): int
    {
        return $this->classes_used ?? $this->bookings()->whereIn('status', [ClassBookingStatus::Attended, ClassBookingStatus::NoShow])->count();
    }

    /**
     * How many of its classes are held by places booked, still to happen.
     */
    public function classesHeld(): int
    {
        return $this->classes_held ?? $this->bookings()->where('status', ClassBookingStatus::Booked)->count();
    }

    /**
     * How many classes are neither used nor held: what can still be booked.
     */
    public function classesLeftToBook(): int
    {
        return max(0, $this->classes_count - $this->classesUsed() - $this->classesHeld());
    }

    /**
     * How many classes are not yet used.
     */
    public function classesLeft(): int
    {
        return max(0, $this->classes_count - $this->classesUsed());
    }

    /**
     * Where the pass stands on the day.
     */
    public function statusOn(CarbonImmutable $day): ClassPassStatus
    {
        return match (true) {
            $this->cancelled_at !== null => ClassPassStatus::Cancelled,
            $this->classesUsed() >= $this->classes_count => ClassPassStatus::UsedUp,
            $day->greaterThan($this->ends_on) => ClassPassStatus::Expired,
            default => ClassPassStatus::Active,
        };
    }

    /**
     * The pass type's name, even if it has been archived since.
     */
    public function typeName(): string
    {
        return (string) ClassPassType::query()->acrossOrganizations()->withTrashed()->whereKey($this->class_pass_type_id)->value('name');
    }

    /**
     * With the classes used and held counted, so lists don't count per pass.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withClassCounts(Builder $query): void
    {
        $query->withCount([
            'bookings as classes_used' => fn (Builder $bookings) => $bookings->whereIn('status', [ClassBookingStatus::Attended, ClassBookingStatus::NoShow]),
            'bookings as classes_held' => fn (Builder $bookings) => $bookings->where('status', ClassBookingStatus::Booked),
        ]);
    }

    /**
     * Passes not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notCancelled(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * The passes the staff member may see: sold at their branches.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();

        $query->when($branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $branchIds));
    }

    /**
     * The places booked with the pass.
     *
     * @return HasMany<ClassBooking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class);
    }

    /**
     * The member it was sold to, even if they have been archived since.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<ClassPassType, $this> */
    public function passType(): BelongsTo
    {
        return $this->belongsTo(ClassPassType::class, 'class_pass_type_id')->withTrashed();
    }

    /**
     * The branch it was sold at.
     *
     * @return BelongsTo<Branch, $this>
     */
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
    public function cancelledBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'cancelled_by_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => AsMoney::class.':price_minor,currency',
            'list_price' => AsMoney::class.':list_price_minor,currency',
            'classes_count' => 'integer',
            'sold_in_app' => 'boolean',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}

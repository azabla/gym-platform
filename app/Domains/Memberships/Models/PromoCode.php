<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Models;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\LogsMoneyChanges;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Events\PromoCodeGivenToMember;
use App\Domains\Memberships\Exceptions\PromoCodeRefused;
use App\Domains\Memberships\Policies\PromoCodePolicy;
use App\Domains\Memberships\Pricing\Sale;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Database\Factories\PromoCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A code the gym shares, such as NEWYEAR, worth a discount on a plan when a
 * member buys it in the app or at the desk. The discount is kept as staff type
 * it ("20%" or "500"). A code may have first and last days (the gym's), a
 * total number of uses, a limit of one use per member, and a list of plans.
 * A use is a membership sold with the code. Archiving (a soft delete) stops
 * new uses. See ADR 0030. It also covers training and class passes as its
 * coverage says (ADR 0058). A code given to one member (member_id) can be
 * used by that member only (ADR 0061).
 *
 * @property int|null $uses_count Counted by withUsesCount().
 * @property int|null $member_id
 * @property string|null $note
 * @property string|null $offer The name codes given together share (ADR 0062).
 * @property int|null $scheduled_offer_id The scheduled offer that gave it (ADR 0066).
 */
#[Fillable(['code', 'discount', 'starts_on', 'ends_on', 'max_uses', 'once_per_member'])]
#[UseFactory(PromoCodeFactory::class)]
#[UsePolicy(PromoCodePolicy::class)]
class PromoCode extends Model
{
    /** @use HasFactory<PromoCodeFactory> */
    use BelongsToOrganization, HasFactory, LogsMoneyChanges, SoftDeletes;

    /** A code is 3 to 30 letters, digits or dashes. */
    public const PATTERN = '/^[A-Za-z0-9-]{3,30}$/';

    /** How long a code given to one member lasts unless staff say otherwise (ADR 0061). */
    public const GIVEN_FOR_DAYS = 30;

    /** The most members one offer is given to at once (ADR 0062). */
    public const MOST_MEMBERS_AT_ONCE = 500;

    /** The letters a given code is made of: no 0/O or 1/I, which are easy to mix up. */
    private const GIVEN_CODE_LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * The same defaults as the database columns, so a new code knows them before it is saved.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'once_per_member' => true,
        'available_for_all_plans' => true,
        'covers_plans' => true,
        'training_cover' => 'none',
        'class_passes_cover' => 'none',
    ];

    /**
     * Give the member a code of their own (ADR 0061): used once, by them
     * only, from today until the last day (30 days on unless given), for
     * plans and all training and class passes as chosen, and the member is
     * told (PromoCodeGivenToMember). Its text is made
     * up, such as GIFT-7K2QXM, so it never carries the member's name. One
     * given for a friend (ADR 0076) names them, and no staff member.
     *
     * @throws InvalidDiscount when the discount can't be read
     */
    public static function giveTo(
        Member $member,
        string $discount,
        ?Staff $givenBy,
        CarbonImmutable $today,
        ?CarbonImmutable $endsOn = null,
        bool $coversPlans = true,
        Coverage $training = Coverage::All,
        Coverage $classPasses = Coverage::All,
        ?string $note = null,
        ?string $offer = null,
        ?int $scheduledOfferId = null,
        ?Member $forFriend = null,
    ): self {
        Discount::parse(trim($discount), '');

        return DB::transaction(function () use ($member, $discount, $givenBy, $today, $endsOn, $coversPlans, $training, $classPasses, $note, $offer, $scheduledOfferId, $forFriend): self {
            $promoCode = new self([
                'code' => self::newGivenCode(),
                'discount' => trim($discount),
                'starts_on' => $today,
                'ends_on' => $endsOn ?? $today->addDays(self::GIVEN_FOR_DAYS),
                'max_uses' => 1,
                'once_per_member' => true,
            ]);
            $promoCode->organization()->associate($member->organization_id);
            $promoCode->member()->associate($member);
            $promoCode->createdBy()->associate($givenBy);
            $promoCode->forceFill([
                'covers_plans' => $coversPlans,
                'note' => filled($note) ? trim((string) $note) : null,
                'offer' => filled($offer) ? trim((string) $offer) : null,
                'scheduled_offer_id' => $scheduledOfferId,
                'referred_member_id' => $forFriend?->id,
            ]);
            $promoCode->save();
            $promoCode->coverTraining($training === Coverage::Chosen ? Coverage::None : $training);
            $promoCode->coverClassPasses($classPasses === Coverage::Chosen ? Coverage::None : $classPasses);

            PromoCodeGivenToMember::dispatch($promoCode);

            return $promoCode;
        });
    }

    /**
     * Give each member a code of their own on the same terms, under the
     * offer's name (ADR 0062), as giveTo() does for one. Members who are
     * archived or being erased, and those at branches the staff member
     * doesn't work at, are skipped.
     *
     * @param  iterable<Member>  $members
     * @return array{given: list<self>, skipped: int}
     *
     * @throws InvalidDiscount when the discount can't be read
     * @throws InvalidArgumentException for more than MOST_MEMBERS_AT_ONCE members
     */
    public static function giveToEach(
        iterable $members,
        string $offer,
        string $discount,
        Staff $givenBy,
        CarbonImmutable $today,
        ?CarbonImmutable $endsOn = null,
        bool $coversPlans = true,
        Coverage $training = Coverage::All,
        Coverage $classPasses = Coverage::All,
        ?string $note = null,
        ?int $scheduledOfferId = null,
    ): array {
        $members = is_array($members) ? array_values($members) : iterator_to_array($members, false);

        if (count($members) > self::MOST_MEMBERS_AT_ONCE) {
            throw new InvalidArgumentException('An offer goes to at most '.self::MOST_MEMBERS_AT_ONCE.' members at once.');
        }

        Discount::parse(trim($discount), '');
        $receiving = array_values(array_filter($members, fn (Member $member): bool => self::mayReceive($member, $givenBy)));

        $given = DB::transaction(fn (): array => array_map(fn (Member $member): self => self::giveTo(
            $member, $discount, $givenBy, $today, $endsOn, $coversPlans, $training, $classPasses, $note, $offer, $scheduledOfferId,
        ), $receiving));

        return ['given' => $given, 'skipped' => count($members) - count($receiving)];
    }

    /**
     * Whether the member may be given a code by the staff member as one of
     * many: still with the gym, not being erased, and at a branch they work at.
     */
    public static function mayReceive(Member $member, Staff $givenBy): bool
    {
        return ! $member->trashed() && ! $member->isBeingErased() && $member->organization_id === $givenBy->organization_id
            && $givenBy->worksAtEach([$member->home_branch_id]);
    }

    /**
     * A code not used at the gym before, archived ones included.
     */
    private static function newGivenCode(): string
    {
        do {
            $code = 'GIFT-';

            for ($i = 0; $i < 6; $i++) {
                $code .= self::GIVEN_CODE_LETTERS[random_int(0, strlen(self::GIVEN_CODE_LETTERS) - 1)];
            }
        } while (self::codeTakenBy($code) !== null);

        return $code;
    }

    /**
     * Whether the code was given to one member only (ADR 0061).
     */
    public function isForOneMember(): bool
    {
        return $this->member_id !== null;
    }

    /**
     * Whether it is the reward for a friend the member sent (ADR 0076). The
     * friend's own welcome code isn't.
     */
    public function isAReferralReward(): bool
    {
        return $this->referred_member_id !== null && $this->referred_member_id !== $this->member_id;
    }

    /**
     * The gym's code as a member or staff member typed it, ignoring capitals
     * and spaces around it. Archived codes aren't found.
     */
    public static function findByCode(string $typed): ?self
    {
        return static::query()->where('code', self::tidy($typed))->first();
    }

    /**
     * Codes are kept in capitals, without spaces around them.
     */
    public static function tidy(string $typed): string
    {
        return mb_strtoupper(trim($typed));
    }

    /**
     * The gym's code that already has this text, archived ones included,
     * if any: a code on an old poster never means something else.
     */
    public static function codeTakenBy(string $typed, ?self $ignoring = null): ?self
    {
        $query = self::query()->withTrashed()->where('code', self::tidy($typed));

        if ($ignoring !== null) {
            $query->whereKeyNot($ignoring->getKey());
        }

        return $query->first();
    }

    /**
     * Why the code can't be used for the member's plan today, or null when it
     * can. A code that would make the plan free is allowed here; only the app
     * refuses it, since Chapa can't take nothing.
     */
    public function refusalToUse(Member $member, Plan|Sale $sold, CarbonImmutable $today): ?PromoCodeRefused
    {
        $sale = self::saleOf($sold);
        $refusal = $this->refusalFor($member, $today);

        if ($refusal !== null) {
            return $refusal;
        }

        if (! $this->isFor($sale)) {
            return PromoCodeRefused::notFor($sale);
        }

        try {
            $this->priceFor($sale);
        } catch (InvalidDiscount) {
            return PromoCodeRefused::takesTooMuchOffThe($sale);
        }

        return null;
    }

    /**
     * Why the member can't use the code today, whatever the plan, or null
     * when they can: whose it is, its dates, its total and once per member.
     */
    public function refusalFor(Member $member, CarbonImmutable $today): ?PromoCodeRefused
    {
        if ($this->member_id !== null && $this->member_id !== $member->id) {
            return PromoCodeRefused::forAnotherMember();
        }

        if ($this->starts_on !== null && $today->lessThan($this->starts_on)) {
            return PromoCodeRefused::notStarted($this->starts_on);
        }

        if ($this->ends_on !== null && $today->greaterThan($this->ends_on)) {
            return PromoCodeRefused::ended($this->ends_on);
        }

        if ($this->max_uses !== null && $this->usesCount() >= $this->max_uses) {
            return PromoCodeRefused::usedUp();
        }

        if ($this->once_per_member && $this->isUsedBy($member)) {
            return PromoCodeRefused::alreadyUsedByTheMember();
        }

        return null;
    }

    /**
     * The plan's price with the code, or null when the code isn't for the
     * plan or takes more off than it costs.
     */
    public function priceIfFor(Plan|Sale $sold): ?Money
    {
        $sale = self::saleOf($sold);

        if (! $this->isFor($sale)) {
            return null;
        }

        try {
            return $this->priceFor($sale);
        } catch (InvalidDiscount) {
            return null;
        }
    }

    public function isForPlan(Plan $plan): bool
    {
        return $this->isFor(Sale::ofPlan($plan));
    }

    /**
     * Whether the code covers what is being sold (ADR 0058): plans as before,
     * training packages and class passes as their coverage says.
     */
    public function isFor(Sale $sale): bool
    {
        return match ($sale->kind) {
            SaleKind::Plan => $this->covers_plans && ($this->available_for_all_plans || $this->plans()->whereKey($sale->id)->exists()),
            SaleKind::Training => $this->training_cover === Coverage::All
                || ($this->training_cover === Coverage::Chosen && in_array($sale->id, $this->trainingPackageIds(), true)),
            SaleKind::ClassPass => $this->class_passes_cover === Coverage::All
                || ($this->class_passes_cover === Coverage::Chosen && in_array($sale->id, $this->classPassTypeIds(), true)),
        };
    }

    /**
     * The training packages the code is limited to while its training
     * coverage is chosen ones.
     *
     * @return list<int>
     */
    public function trainingPackageIds(): array
    {
        return array_map('intval', DB::table('promo_code_training_package')->where('promo_code_id', $this->id)->orderBy('training_package_id')->pluck('training_package_id')->all());
    }

    /**
     * The class pass types the code is limited to while its class pass
     * coverage is chosen ones.
     *
     * @return list<int>
     */
    public function classPassTypeIds(): array
    {
        return array_map('intval', DB::table('class_pass_type_promo_code')->where('promo_code_id', $this->id)->orderBy('class_pass_type_id')->pluck('class_pass_type_id')->all());
    }

    /**
     * Say what the code covers of training (ADR 0058): none, all, or the
     * training packages given.
     *
     * @param  list<int>  $trainingPackageIds
     */
    public function coverTraining(Coverage $coverage, array $trainingPackageIds = []): void
    {
        $this->cover('training_cover', 'promo_code_training_package', 'training_package_id', $coverage, $trainingPackageIds);
    }

    /**
     * Say what the code covers of class passes (ADR 0058): none, all, or the
     * class pass types given.
     *
     * @param  list<int>  $classPassTypeIds
     */
    public function coverClassPasses(Coverage $coverage, array $classPassTypeIds = []): void
    {
        $this->cover('class_passes_cover', 'class_pass_type_promo_code', 'class_pass_type_id', $coverage, $classPassTypeIds);
    }

    /**
     * @param  list<int>  $ids
     */
    private function cover(string $column, string $table, string $idColumn, Coverage $coverage, array $ids): void
    {
        DB::transaction(function () use ($column, $table, $idColumn, $coverage, $ids): void {
            $this->forceFill([$column => $coverage])->save();
            DB::table($table)->where('promo_code_id', $this->id)->delete();

            if ($coverage === Coverage::Chosen) {
                DB::table($table)->insert(array_map(fn (int $id): array => [
                    'organization_id' => $this->organization_id,
                    'promo_code_id' => $this->id,
                    $idColumn => $id,
                ], array_values(array_unique($ids))));
            }
        });
    }

    /**
     * Whether the member has bought anything with the code: a membership,
     * training or a class pass (ADR 0058).
     */
    public function isUsedBy(Member $member): bool
    {
        return $this->memberships()->whereBelongsTo($member)->exists()
            || DB::table('training_packs')->where('promo_code_id', $this->id)->where('member_id', $member->id)->exists()
            || DB::table('class_passes')->where('promo_code_id', $this->id)->where('member_id', $member->id)->exists();
    }

    private static function saleOf(Plan|Sale $sold): Sale
    {
        return $sold instanceof Plan ? Sale::ofPlan($sold) : $sold;
    }

    /**
     * The discount, with the code as its reason.
     */
    public function discount(): Discount
    {
        return Discount::parse($this->discount, $this->discountReason());
    }

    public function discountReason(): string
    {
        return "Promo code {$this->code}";
    }

    /**
     * The price with the code of what is being sold.
     *
     * @throws InvalidDiscount when the code takes more off than it costs
     */
    public function priceFor(Plan|Sale $sold): Money
    {
        return $this->discount()->appliedTo(self::saleOf($sold)->listPrice);
    }

    /**
     * How many memberships, training packs and class passes were sold with
     * the code, cancelled ones included (ADR 0058).
     */
    public function usesCount(): int
    {
        if ($this->uses_count !== null) {
            return (int) $this->uses_count;
        }

        return $this->memberships()->count()
            + DB::table('training_packs')->where('promo_code_id', $this->id)->count()
            + DB::table('class_passes')->where('promo_code_id', $this->id)->count();
    }

    /**
     * The SQL counting a code's uses: memberships, training packs and class
     * passes sold with it (ADR 0058).
     */
    public const USES_SQL = '((SELECT count(*) FROM memberships WHERE memberships.promo_code_id = promo_codes.id) + (SELECT count(*) FROM training_packs WHERE training_packs.promo_code_id = promo_codes.id) + (SELECT count(*) FROM class_passes WHERE class_passes.promo_code_id = promo_codes.id))';

    /**
     * With its uses counted, so lists don't count per code.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withUsesCount(Builder $query): void
    {
        $query->addSelect('promo_codes.*')->selectRaw(self::USES_SQL.' AS uses_count');
    }

    /**
     * The ids of the plans the code is limited to, or null when it is for
     * every plan.
     *
     * @return list<int>|null
     */
    public function limitedToPlanIds(): ?array
    {
        return $this->available_for_all_plans ? null : array_map('intval', $this->plans()->pluck('plans.id')->all());
    }

    public function makeAvailableForAllPlans(): void
    {
        DB::transaction(function (): void {
            $this->plans()->detach();
            $this->forceFill(['available_for_all_plans' => true])->save();
        });
    }

    public function makeAvailableOnlyFor(Plan ...$plans): void
    {
        DB::transaction(function () use ($plans): void {
            $this->forceFill(['available_for_all_plans' => false])->save();
            $this->plans()->syncWithPivotValues(
                array_map(fn (Plan $plan): int => $plan->getKey(), $plans),
                ['organization_id' => $this->organization_id],
            );
        });
    }

    /**
     * The plans the code is limited to. Ignored while it is for every plan.
     *
     * @return BelongsToMany<Plan, $this>
     */
    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class)->withTrashed();
    }

    /**
     * The memberships sold with the code: its uses.
     *
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * The member the code was given to, if it is for one member only (ADR 0061).
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'created_by_staff_id')->withTrashed();
    }

    /**
     * Codes are stored in capitals, however they were typed.
     *
     * @return Attribute<string, string>
     */
    protected function code(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => self::tidy($value));
    }

    protected function moneyChangeAction(): ActivityAction
    {
        return ActivityAction::PromoCodeSaved;
    }

    /**
     * A new code, or a change to what it takes off, when, or how often (ADR 0046).
     *
     * @return array<string, scalar|Money|CarbonImmutable|null>|null
     */
    protected function moneyChangeDetails(bool $created): ?array
    {
        if (! $created && ! $this->wasChanged(['discount', 'starts_on', 'ends_on', 'max_uses'])) {
            return null;
        }

        return [
            'code' => $this->code,
            'discount' => $this->discount,
            'was_discount' => ! $created && $this->wasChanged('discount') ? (string) $this->getRawOriginal('discount') : null,
            'starts_on' => $this->starts_on,
            'ends_on' => $this->ends_on,
            'max_uses' => $this->max_uses,
        ];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'max_uses' => 'integer',
            'member_id' => 'integer',
            'referred_member_id' => 'integer',
            'once_per_member' => 'boolean',
            'available_for_all_plans' => 'boolean',
            'covers_plans' => 'boolean',
            'training_cover' => Coverage::class,
            'class_passes_cover' => Coverage::class,
        ];
    }
}

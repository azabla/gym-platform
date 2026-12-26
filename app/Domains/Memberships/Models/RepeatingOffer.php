<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Models;

use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Events\RepeatingOfferStopped;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Policies\RepeatingOfferPolicy;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use App\Domains\Shared\Repeats\Repetition;
use Carbon\CarbonImmutable;
use Database\Factories\RepeatingOfferFactory;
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
 * An offer that repeats to a saved audience (ADR 0066), monthly or weekly.
 * Each run is a scheduled offer for the audience, made a day before it
 * goes, so it can be changed or cancelled alone; it is given as any offer
 * for an audience (ADR 0064, 0065). A member who still holds a live code
 * from an earlier run is skipped. A run missed while the gym was paused is
 * not made up.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $created_by_staff_id
 * @property int $audience_id
 * @property string $offer
 * @property string $discount
 * @property int $valid_days
 * @property bool $covers_plans
 * @property bool $covers_training
 * @property bool $covers_class_passes
 * @property string|null $note
 * @property string $frequency
 * @property int $day
 * @property string $time
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property CarbonImmutable|null $next_run_at
 * @property CarbonImmutable|null $stopped_at
 */
#[UseFactory(RepeatingOfferFactory::class)]
#[UsePolicy(RepeatingOfferPolicy::class)]
class RepeatingOffer extends Model
{
    /** @use HasFactory<RepeatingOfferFactory> */
    use BelongsToOrganization, HasFactory;

    /** How long ahead of its time a run is made. */
    public const MADE_HOURS_AHEAD = 24;

    /** How long each run's codes last unless staff say otherwise. */
    public const VALID_DAYS = 14;

    public const MOST_VALID_DAYS = 90;

    /**
     * Start an offer repeating to the audience.
     *
     * @throws ScheduledOfferRefused for an archived audience, a discount that doesn't read or covering nothing
     */
    public static function start(
        Staff $by,
        Audience $audience,
        Repetition $repetition,
        string $offer,
        string $discount,
        int $validDays = self::VALID_DAYS,
        bool $coversPlans = true,
        bool $coversTraining = true,
        bool $coversClassPasses = true,
        ?string $note = null,
    ): self {
        self::refuseTerms($audience, $discount, $coversPlans, $coversTraining, $coversClassPasses);

        $repeating = new self;
        $repeating->forceFill([
            'organization_id' => $by->organization_id,
            'created_by_staff_id' => $by->id,
            'audience_id' => $audience->id,
            'offer' => trim($offer),
            'discount' => trim($discount),
            'valid_days' => max(1, min(self::MOST_VALID_DAYS, $validDays)),
            'covers_plans' => $coversPlans,
            'covers_training' => $coversTraining,
            'covers_class_passes' => $coversClassPasses,
            'note' => filled($note) ? trim((string) $note) : null,
            ...self::columnsOf($repetition),
            'next_run_at' => $repetition->nextAfter(CarbonImmutable::now()),
        ])->save();

        return $repeating;
    }

    /**
     * Change its terms, audience or when it repeats; runs already made
     * keep theirs.
     *
     * @param  array{audience?: Audience, offer?: string, discount?: string, valid_days?: int, covers_plans?: bool, covers_training?: bool, covers_class_passes?: bool, note?: string|null, repetition?: Repetition}  $changes
     *
     * @throws ScheduledOfferRefused as start() does
     */
    public function change(array $changes): void
    {
        $audience = $changes['audience'] ?? null;
        self::refuseTerms(
            $audience ?? $this->audience()->firstOrFail(),
            $changes['discount'] ?? $this->discount,
            $changes['covers_plans'] ?? $this->covers_plans,
            $changes['covers_training'] ?? $this->covers_training,
            $changes['covers_class_passes'] ?? $this->covers_class_passes,
        );

        $values = array_filter([
            'audience_id' => $audience?->id,
            'offer' => isset($changes['offer']) ? trim($changes['offer']) : null,
            'discount' => isset($changes['discount']) ? trim($changes['discount']) : null,
            'valid_days' => isset($changes['valid_days']) ? max(1, min(self::MOST_VALID_DAYS, $changes['valid_days'])) : null,
            'covers_plans' => $changes['covers_plans'] ?? null,
            'covers_training' => $changes['covers_training'] ?? null,
            'covers_class_passes' => $changes['covers_class_passes'] ?? null,
        ], fn (mixed $value): bool => $value !== null);

        if (array_key_exists('note', $changes)) {
            $values['note'] = filled($changes['note']) ? trim((string) $changes['note']) : null;
        }

        if (isset($changes['repetition']) && $this->stopped_at === null) {
            $values = [...$values, ...self::columnsOf($changes['repetition']), 'next_run_at' => $changes['repetition']->nextAfter(CarbonImmutable::now())];
        }

        $this->forceFill($values)->save();
    }

    /**
     * Stop it: no more runs, and the run made but not yet given is cancelled.
     */
    public function stop(): void
    {
        DB::transaction(function (): void {
            $this->forceFill(['stopped_at' => CarbonImmutable::now(), 'next_run_at' => null])->save();
            $this->runs()->whereNull('sent_at')->whereNull('cancelled_at')->whereNull('not_given_at')->get()
                ->each(fn (ScheduledOffer $run): bool => $run->cancel());
        });
    }

    /**
     * Make the runs due within a day, at the gym. Returns how many were made:
     * none while its platform plan doesn't include offers (ADR 0081), and
     * those missed then are skipped, as when it was paused.
     */
    public static function makeDue(Organization $gym): int
    {
        if (! app(Packages::class)->includes(Feature::Offers, $gym)) {
            return 0;
        }

        $made = 0;

        self::query()->running()
            ->where('organization_id', $gym->id)
            ->where('next_run_at', '<=', CarbonImmutable::now()->addHours(self::MADE_HOURS_AHEAD))
            ->orderBy('id')
            ->each(function (self $repeating) use (&$made): void {
                $made += $repeating->makeNextRun() === null ? 0 : 1;
            });

        return $made;
    }

    /**
     * Make the next run, once, if it is within a day: a run whose time has
     * already passed (the gym was paused) is skipped for the next one. An
     * archived audience stops it.
     */
    public function makeNextRun(): ?ScheduledOffer
    {
        $now = CarbonImmutable::now();
        $runAt = $this->next_run_at;

        if ($this->stopped_at !== null || $runAt === null || $runAt->greaterThan($now->addHours(self::MADE_HOURS_AHEAD))) {
            return null;
        }

        if ($this->audience()->firstOrFail()->trashed()) {
            $this->stop();
            RepeatingOfferStopped::dispatch($this);

            return null;
        }

        $repetition = $this->repetition();

        return DB::transaction(function () use ($runAt, $now, $repetition): ?ScheduledOffer {
            $next = $repetition->nextAfter($runAt->lessThanOrEqualTo($now) ? $now : $runAt);
            $claimed = $this->newQueryWithoutScopes()
                ->whereKey($this->id)
                ->where('next_run_at', $runAt)
                ->update(['next_run_at' => $next]) === 1;
            $this->refresh();

            if (! $claimed || $runAt->lessThanOrEqualTo($now)) {
                return null;
            }

            return ScheduledOffer::runOf($this, $runAt);
        });
    }

    public function repetition(): Repetition
    {
        return new Repetition(
            $this->frequency,
            $this->day,
            $this->time,
            Organization::query()->findOrFail($this->organization_id)->timezone,
            $this->starts_on->toDateString(),
            $this->ends_on?->toDateString(),
        );
    }

    /**
     * Repeating offers not stopped.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function running(Builder $query): void
    {
        $query->whereNull('stopped_at');
    }

    /**
     * Repeating offers a manager sees: those they made. Owners see every one.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $query->when($staff->role !== StaffRole::Owner, fn (Builder $query): Builder => $query->where('created_by_staff_id', $staff->id));
    }

    /** @return BelongsTo<Audience, $this> */
    public function audience(): BelongsTo
    {
        return $this->belongsTo(Audience::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'created_by_staff_id')->withTrashed();
    }

    /**
     * Its runs, each a scheduled offer.
     *
     * @return HasMany<ScheduledOffer, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(ScheduledOffer::class);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'valid_days' => 'integer',
            'covers_plans' => 'boolean',
            'covers_training' => 'boolean',
            'covers_class_passes' => 'boolean',
            'day' => 'integer',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'next_run_at' => 'immutable_datetime',
            'stopped_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return array{frequency: string, day: int, time: string, starts_on: string, ends_on: string|null}
     */
    private static function columnsOf(Repetition $repetition): array
    {
        return $repetition->toArray();
    }

    /**
     * @throws ScheduledOfferRefused
     */
    private static function refuseTerms(Audience $audience, string $discount, bool $coversPlans, bool $coversTraining, bool $coversClassPasses): void
    {
        if ($audience->trashed()) {
            throw ScheduledOfferRefused::audienceArchived();
        }

        try {
            Discount::parse(trim($discount), '');
        } catch (InvalidDiscount) {
            throw ScheduledOfferRefused::unreadableDiscount();
        }

        if (! $coversPlans && ! $coversTraining && ! $coversClassPasses) {
            throw ScheduledOfferRefused::coversNothing();
        }
    }
}

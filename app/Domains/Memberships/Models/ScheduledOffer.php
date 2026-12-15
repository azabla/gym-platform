<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Models;

use App\Domains\Members\Models\Audience;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Enums\Coverage;
use App\Domains\Memberships\Enums\ScheduledOfferStatus;
use App\Domains\Memberships\Events\ScheduledOfferGiven;
use App\Domains\Memberships\Events\ScheduledOfferNotGiven;
use App\Domains\Memberships\Exceptions\ScheduledOfferRefused;
use App\Domains\Memberships\Policies\ScheduledOfferPolicy;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Discount\Discount;
use App\Domains\Shared\Discount\Exceptions\InvalidDiscount;
use Carbon\CarbonImmutable;
use Database\Factories\ScheduledOfferFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * One offer to many members (ADR 0062), scheduled to be given later (ADR
 * 0064). The members are chosen when it is scheduled; when its time comes
 * each still allowed (PromoCode::mayReceive) gets a code of their own, from
 * that day until the last day, given in the name of the staff member who
 * scheduled it. Until then its terms and time can be changed, or it can be
 * cancelled. Those changes go by its own key, so they work with or without
 * a current gym. It may go to a saved audience instead (ADR 0065): its
 * members are worked out when it goes, outside this domain, and passed to
 * give(); an audience past 500 members then means it isn't given.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $scheduled_by_staff_id
 * @property string $offer
 * @property string $discount
 * @property CarbonImmutable $ends_on
 * @property bool $covers_plans
 * @property bool $covers_training
 * @property bool $covers_class_passes
 * @property string|null $note
 * @property CarbonImmutable $send_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $given_count
 * @property int|null $skipped_count
 * @property int|null $audience_id
 * @property CarbonImmutable|null $not_given_at
 * @property int|null $not_given_count
 * @property int|null $repeating_offer_id
 */
#[UseFactory(ScheduledOfferFactory::class)]
#[UsePolicy(ScheduledOfferPolicy::class)]
class ScheduledOffer extends Model
{
    /** @use HasFactory<ScheduledOfferFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * The same defaults as the database columns, so a new offer knows them before it is saved.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'covers_plans' => true,
        'covers_training' => true,
        'covers_class_passes' => true,
    ];

    /**
     * Why an offer to that many members (null when they are worked out
     * later, for an audience), on these terms, can't be given at that time,
     * or null when it can: up to 500 members, a time in the
     * future, a discount that reads, a last day no earlier than the gym's
     * day it is given, and something covered.
     */
    public static function refusalToSchedule(
        Staff $scheduledBy,
        ?int $members,
        CarbonImmutable $sendAt,
        string $discount,
        CarbonImmutable $endsOn,
        bool $coversPlans,
        bool $coversTraining,
        bool $coversClassPasses,
    ): ?ScheduledOfferRefused {
        if ($members === 0) {
            return ScheduledOfferRefused::noMembers();
        }

        if ($members !== null && $members > PromoCode::MOST_MEMBERS_AT_ONCE) {
            return ScheduledOfferRefused::tooManyMembers(PromoCode::MOST_MEMBERS_AT_ONCE);
        }

        if (! $sendAt->isFuture()) {
            return ScheduledOfferRefused::notInTheFuture();
        }

        try {
            Discount::parse(trim($discount), '');
        } catch (InvalidDiscount) {
            return ScheduledOfferRefused::unreadableDiscount();
        }

        $givenOn = self::gymDayOf($sendAt, $scheduledBy);

        if ($endsOn->startOfDay()->lt($givenOn)) {
            return ScheduledOfferRefused::endsBeforeItIsGiven($givenOn);
        }

        if (! $coversPlans && ! $coversTraining && ! $coversClassPasses) {
            return ScheduledOfferRefused::coversNothing();
        }

        return null;
    }

    /**
     * Schedule the offer for the members at the staff member's gym.
     *
     * @param  iterable<Member>  $members
     *
     * @throws ScheduledOfferRefused when refusalToSchedule() refuses it
     */
    public static function schedule(
        Staff $scheduledBy,
        iterable $members,
        CarbonImmutable $sendAt,
        string $offer,
        string $discount,
        CarbonImmutable $endsOn,
        bool $coversPlans = true,
        bool $coversTraining = true,
        bool $coversClassPasses = true,
        ?string $note = null,
    ): self {
        $memberIds = [];

        foreach ($members as $member) {
            $memberIds[$member->id] = $member->id;
        }

        $refusal = self::refusalToSchedule($scheduledBy, count($memberIds), $sendAt, $discount, $endsOn, $coversPlans, $coversTraining, $coversClassPasses);

        if ($refusal !== null) {
            throw $refusal;
        }

        return DB::transaction(function () use ($scheduledBy, $memberIds, $sendAt, $offer, $discount, $endsOn, $coversPlans, $coversTraining, $coversClassPasses, $note): self {
            $scheduled = new self;
            $scheduled->forceFill([
                'organization_id' => $scheduledBy->organization_id,
                'scheduled_by_staff_id' => $scheduledBy->id,
                'offer' => trim($offer),
                'discount' => trim($discount),
                'ends_on' => $endsOn->toDateString(),
                'covers_plans' => $coversPlans,
                'covers_training' => $coversTraining,
                'covers_class_passes' => $coversClassPasses,
                'note' => filled($note) ? trim((string) $note) : null,
                'send_at' => $sendAt->utc(),
            ])->save();

            $scheduled->members()->attach(array_fill_keys(array_values($memberIds), ['organization_id' => $scheduledBy->organization_id]));

            return $scheduled;
        });
    }

    /**
     * Schedule the offer for a saved audience at the staff member's gym
     * (ADR 0065), whose members are worked out when it goes. $membersNow is
     * how many it holds now for the staff member: over 500 is refused.
     *
     * @throws ScheduledOfferRefused when refused, or the audience is archived
     */
    public static function scheduleFor(
        Staff $scheduledBy,
        Audience $audience,
        int $membersNow,
        CarbonImmutable $sendAt,
        string $offer,
        string $discount,
        CarbonImmutable $endsOn,
        bool $coversPlans = true,
        bool $coversTraining = true,
        bool $coversClassPasses = true,
        ?string $note = null,
    ): self {
        if ($audience->trashed()) {
            throw ScheduledOfferRefused::audienceArchived();
        }

        if ($membersNow > PromoCode::MOST_MEMBERS_AT_ONCE) {
            throw ScheduledOfferRefused::audienceTooLarge($membersNow, PromoCode::MOST_MEMBERS_AT_ONCE);
        }

        $refusal = self::refusalToSchedule($scheduledBy, null, $sendAt, $discount, $endsOn, $coversPlans, $coversTraining, $coversClassPasses);

        if ($refusal !== null) {
            throw $refusal;
        }

        $scheduled = new self;
        $scheduled->forceFill([
            'organization_id' => $scheduledBy->organization_id,
            'scheduled_by_staff_id' => $scheduledBy->id,
            'audience_id' => $audience->id,
            'offer' => trim($offer),
            'discount' => trim($discount),
            'ends_on' => $endsOn->toDateString(),
            'covers_plans' => $coversPlans,
            'covers_training' => $coversTraining,
            'covers_class_passes' => $coversClassPasses,
            'note' => filled($note) ? trim((string) $note) : null,
            'send_at' => $sendAt->utc(),
        ])->save();

        return $scheduled;
    }

    /**
     * A run of a repeating offer (ADR 0066): for its audience, on its terms
     * now, given at that time, its codes lasting its days from that day.
     * Whether the audience is too large is decided when it is given.
     */
    public static function runOf(RepeatingOffer $repeating, CarbonImmutable $sendAt): self
    {
        $givenOn = self::gymDayOf($sendAt, Staff::query()->withTrashed()->findOrFail($repeating->created_by_staff_id));

        $run = new self;
        $run->forceFill([
            'organization_id' => $repeating->organization_id,
            'scheduled_by_staff_id' => $repeating->created_by_staff_id,
            'audience_id' => $repeating->audience_id,
            'repeating_offer_id' => $repeating->id,
            'offer' => $repeating->offer,
            'discount' => $repeating->discount,
            'ends_on' => $givenOn->addDays($repeating->valid_days - 1)->toDateString(),
            'covers_plans' => $repeating->covers_plans,
            'covers_training' => $repeating->covers_training,
            'covers_class_passes' => $repeating->covers_class_passes,
            'note' => $repeating->note,
            'send_at' => $sendAt->utc(),
        ])->save();

        return $run;
    }

    /**
     * Change the offer's terms or time while it is still scheduled. The
     * members stay as chosen. Times are kept in UTC.
     *
     * @param  array{offer?: string, discount?: string, ends_on?: CarbonImmutable, covers_plans?: bool, covers_training?: bool, covers_class_passes?: bool, note?: string|null, send_at?: CarbonImmutable}  $changes
     *
     * @throws ScheduledOfferRefused when it has gone out or been cancelled, or the new terms are refused
     */
    public function edit(array $changes): void
    {
        if (! $this->isScheduled()) {
            throw ScheduledOfferRefused::alreadyGoneOut();
        }

        $sendAt = $changes['send_at'] ?? $this->send_at;
        $endsOn = $changes['ends_on'] ?? $this->ends_on;
        $refusal = self::refusalToSchedule(
            $this->scheduledBy,
            $this->audience_id === null ? $this->members()->count() : null,
            $sendAt,
            $changes['discount'] ?? $this->discount,
            $endsOn,
            $changes['covers_plans'] ?? $this->covers_plans,
            $changes['covers_training'] ?? $this->covers_training,
            $changes['covers_class_passes'] ?? $this->covers_class_passes,
        );

        if ($refusal !== null) {
            throw $refusal;
        }

        $values = array_filter([
            'offer' => isset($changes['offer']) ? trim($changes['offer']) : null,
            'discount' => isset($changes['discount']) ? trim($changes['discount']) : null,
            'ends_on' => $endsOn->toDateString(),
            'covers_plans' => $changes['covers_plans'] ?? null,
            'covers_training' => $changes['covers_training'] ?? null,
            'covers_class_passes' => $changes['covers_class_passes'] ?? null,
            'send_at' => $sendAt->utc(),
        ], fn (mixed $value): bool => $value !== null);

        if (array_key_exists('note', $changes)) {
            $values['note'] = filled($changes['note']) ? trim((string) $changes['note']) : null;
        }

        $edited = $this->newQueryWithoutScopes()
            ->whereKey($this->id)
            ->whereNull('sent_at')
            ->whereNull('cancelled_at')
            ->whereNull('not_given_at')
            ->update($values) === 1;

        $this->refresh();

        if (! $edited) {
            throw ScheduledOfferRefused::alreadyGoneOut();
        }
    }

    /**
     * Cancel the offer. Returns false if it was given or cancelled already.
     */
    public function cancel(): bool
    {
        $cancelled = $this->newQueryWithoutScopes()
            ->whereKey($this->id)
            ->whereNull('sent_at')
            ->whereNull('cancelled_at')
            ->whereNull('not_given_at')
            ->update(['cancelled_at' => CarbonImmutable::now()]) === 1;

        $this->refresh();

        return $cancelled;
    }

    /**
     * Give each member still allowed their own code, once, if the offer is
     * due and nothing else gave or cancelled it first. Codes start on the
     * gym's day it is given. An offer whose last day has passed by then (the
     * gym was paused) is cancelled instead. Run it at the offer's gym.
     * Returns whether this call gave it.
     *
     * An offer for an audience takes its members as worked out now, at the
     * scheduler's branches (App\Audiences\AudienceMembers); more than 500
     * and it isn't given (ScheduledOfferNotGiven).
     *
     * @param  iterable<Member>|null  $audienceMembers
     *
     * @throws LogicException for an audience's offer given without its members
     */
    public function give(?iterable $audienceMembers = null): bool
    {
        if (! $this->isScheduled() || $this->send_at->isFuture()) {
            return false;
        }

        $today = $this->organization->today();

        if ($this->ends_on->lt($today)) {
            $this->cancel();

            return false;
        }

        if ($this->audience_id !== null && $audienceMembers === null) {
            throw new LogicException('An offer for an audience is given with the audience\'s members.');
        }

        $audience = $audienceMembers === null ? null : (is_array($audienceMembers) ? array_values($audienceMembers) : iterator_to_array($audienceMembers, false));

        if ($audience !== null && count($audience) > PromoCode::MOST_MEMBERS_AT_ONCE) {
            return $this->markNotGiven(count($audience));
        }

        $given = DB::transaction(function () use ($today, $audience): bool {
            $claimed = $this->newQueryWithoutScopes()
                ->whereKey($this->id)
                ->due()
                ->update(['sent_at' => CarbonImmutable::now()]) === 1;

            if (! $claimed) {
                return false;
            }

            $members = $audience ?? Member::query()->withTrashed()
                ->whereIn('id', $this->members()->select('members.id'))
                ->orderBy('id')
                ->get();
            $holdingLiveCodes = $this->membersHoldingLiveCodes($today);
            $offered = count($members);
            $members = array_values(array_filter(
                is_array($members) ? $members : $members->all(),
                fn (Member $member): bool => ! in_array($member->id, $holdingLiveCodes, true),
            ));
            $givenBy = Staff::query()->withTrashed()->findOrFail($this->scheduled_by_staff_id);

            $result = PromoCode::giveToEach(
                $members,
                $this->offer,
                $this->discount,
                $givenBy,
                $today,
                endsOn: $this->ends_on,
                coversPlans: $this->covers_plans,
                training: $this->covers_training ? Coverage::All : Coverage::None,
                classPasses: $this->covers_class_passes ? Coverage::All : Coverage::None,
                note: $this->note,
                scheduledOfferId: $this->id,
            );

            $this->newQueryWithoutScopes()->whereKey($this->id)->update([
                'given_count' => count($result['given']),
                'skipped_count' => $result['skipped'] + $offered - count($members),
            ]);
            $this->refresh();

            ScheduledOfferGiven::dispatch($this);

            return true;
        });

        $this->refresh();

        return $given;
    }

    public function status(): ScheduledOfferStatus
    {
        return match (true) {
            $this->not_given_at !== null => ScheduledOfferStatus::NotGiven,
            $this->cancelled_at !== null => ScheduledOfferStatus::Cancelled,
            $this->sent_at !== null => ScheduledOfferStatus::Given,
            default => ScheduledOfferStatus::Scheduled,
        };
    }

    public function isScheduled(): bool
    {
        return $this->status() === ScheduledOfferStatus::Scheduled;
    }

    /**
     * The gym's day the offer is given on.
     */
    public function givenOn(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->send_at->setTimezone($this->organization->timezone)->toDateString());
    }

    /**
     * Offers a manager sees: those they scheduled. Owners see every one.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $query->when($staff->role !== StaffRole::Owner, fn (Builder $query): Builder => $query->where('scheduled_by_staff_id', $staff->id));
    }

    /**
     * The members chosen when it was scheduled, archived ones included.
     *
     * @return BelongsToMany<Member, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'scheduled_offer_members')->withTrashed();
    }

    /**
     * The repeating offer it is a run of, if any (ADR 0066).
     *
     * @return BelongsTo<RepeatingOffer, $this>
     */
    public function repeatingOffer(): BelongsTo
    {
        return $this->belongsTo(RepeatingOffer::class);
    }

    /**
     * The saved audience it goes to, archived or not, or none for members chosen.
     *
     * @return BelongsTo<Audience, $this>
     */
    public function audience(): BelongsTo
    {
        return $this->belongsTo(Audience::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function scheduledBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'scheduled_by_staff_id')->withTrashed();
    }

    /**
     * Offers whose time has come that haven't been given or cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function due(Builder $query): void
    {
        $query->whereNull('sent_at')
            ->whereNull('cancelled_at')
            ->whereNull('not_given_at')
            ->where('send_at', '<=', CarbonImmutable::now());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'ends_on' => 'immutable_date',
            'covers_plans' => 'boolean',
            'covers_training' => 'boolean',
            'covers_class_passes' => 'boolean',
            'send_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'not_given_at' => 'immutable_datetime',
            'not_given_count' => 'integer',
            'given_count' => 'integer',
            'skipped_count' => 'integer',
        ];
    }

    /**
     * For a run of a repeating offer, the members who still hold a code
     * from an earlier run that is unused and not past its last day (ADR
     * 0066): they are skipped, so nobody holds two at once.
     *
     * @return list<int>
     */
    private function membersHoldingLiveCodes(CarbonImmutable $today): array
    {
        if ($this->repeating_offer_id === null) {
            return [];
        }

        return array_map('intval', PromoCode::query()
            ->whereIn('scheduled_offer_id', self::query()->select('id')->where('repeating_offer_id', $this->repeating_offer_id)->whereKeyNot($this->id))
            ->whereNotNull('member_id')
            ->where('ends_on', '>=', $today->toDateString())
            ->whereRaw(PromoCode::USES_SQL.' = 0')
            ->pluck('member_id')
            ->all());
    }

    /**
     * Mark a due offer not given, its audience having that many members, if
     * nothing else gave, cancelled or marked it first.
     */
    private function markNotGiven(int $members): bool
    {
        DB::transaction(function () use ($members): void {
            $marked = $this->newQueryWithoutScopes()
                ->whereKey($this->id)
                ->due()
                ->update(['not_given_at' => CarbonImmutable::now(), 'not_given_count' => $members]) === 1;

            if ($marked) {
                $this->refresh();
                ScheduledOfferNotGiven::dispatch($this);
            }
        });

        $this->refresh();

        return false;
    }

    /**
     * The staff member's gym's day at that moment.
     */
    private static function gymDayOf(CarbonImmutable $moment, Staff $staff): CarbonImmutable
    {
        $timezone = (string) DB::table('organizations')->where('id', $staff->organization_id)->value('timezone');

        return CarbonImmutable::parse($moment->setTimezone($timezone)->toDateString());
    }
}

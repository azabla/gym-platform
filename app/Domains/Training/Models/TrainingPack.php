<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Casts\AsMoney;
use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingPackStatus;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Events\TrainingBoughtInApp;
use App\Domains\Training\Events\TrainingSessionAsked;
use App\Domains\Training\Events\TrainingSessionBooked;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Policies\TrainingPackPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\TrainingPackFactory;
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
 * A training package sold to a member, with the trainer who trains them
 * (ADR 0052). It keeps the package's sessions and price as they were when
 * sold, and runs from its first day for the package's days; sessions not used
 * by its last day are lost. The member pays for it like a membership, through
 * Billing's payments, and a cancelled pack owes nothing more.
 *
 * @property Money $price Stored in the price_minor and currency columns.
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable $ends_on
 * @property CarbonImmutable|null $cancelled_at
 * @property int|null $sessions_used Counted by withSessionCounts().
 * @property int|null $sessions_held Counted by withSessionCounts().
 */
#[UseFactory(TrainingPackFactory::class)]
#[UsePolicy(TrainingPackPolicy::class)]
class TrainingPack extends Model
{
    /** @use HasFactory<TrainingPackFactory> */
    use BelongsToOrganization, HasFactory;

    /**
     * Sell the package to the member, trained by the trainer at the branch,
     * from the given day. See refusalToSell().
     *
     * @throws TrainingRefused
     */
    public static function sell(Member $member, TrainingPackage $package, Staff $trainer, Branch $branch, CarbonImmutable $startsOn, Staff $soldBy): self
    {
        $today = Organization::query()->findOrFail($member->organization_id)->today();
        $refusal = static::refusalToSell($member, $package, $trainer, $branch, $startsOn, $today);

        if ($refusal !== null) {
            throw $refusal;
        }

        return self::record($member, $package, $trainer, $branch, $startsOn, $soldBy);
    }

    /**
     * Sell the package to the member who bought it in the app and paid for it
     * through Chapa (ADR 0053), from today, with the trainer and branch they
     * chose. A package archived since is still sold: they paid for it. Null
     * when it can't be sold any more, because the member left or the trainer
     * no longer trains at the branch; the money is then refunded.
     */
    public static function buyInApp(Member $member, TrainingPackage $package, Staff $trainer, Branch $branch, CarbonImmutable $today): ?self
    {
        if ($member->trashed() || ! static::canTrainAt($trainer, $branch)) {
            return null;
        }

        return self::record($member, $package, $trainer, $branch, $today, null);
    }

    private static function record(Member $member, TrainingPackage $package, Staff $trainer, Branch $branch, CarbonImmutable $startsOn, ?Staff $soldBy): self
    {
        return DB::transaction(function () use ($member, $package, $trainer, $branch, $startsOn, $soldBy): self {
            $pack = new self;
            $pack->organization()->associate($member->organization_id);
            $pack->member()->associate($member);
            $pack->package()->associate($package);
            $pack->trainer()->associate($trainer);
            $pack->branch()->associate($branch);
            $pack->soldBy()->associate($soldBy);
            $pack->sold_in_app = $soldBy === null;
            $pack->sessions_count = $package->sessions_count;
            $pack->price = $package->price;
            $pack->starts_on = $startsOn;
            $pack->ends_on = $package->endsOnFor($startsOn);
            $pack->save();

            Activity::record(ActivityAction::TrainingPackSold, $pack, $soldBy, $branch->id, [
                'package' => $package->name,
                'trainer' => $trainer->user->name,
                'sessions' => $pack->sessions_count,
                'price' => $pack->price,
                'starts_on' => $startsOn,
                'ends_on' => $pack->ends_on,
                'in_app' => $soldBy === null,
            ]);

            if ($soldBy === null) {
                TrainingBoughtInApp::dispatch($pack);
            }

            return $pack;
        });
    }

    /**
     * Why the package can't be sold so, or null when it can: a package on sale
     * at the branch, a trainer who works there, a member not archived, and a
     * first day no earlier than the gym's today.
     */
    public static function refusalToSell(Member $member, TrainingPackage $package, Staff $trainer, Branch $branch, CarbonImmutable $startsOn, CarbonImmutable $today): ?TrainingRefused
    {
        return match (true) {
            $member->trashed() => TrainingRefused::memberArchived(),
            $package->trashed() => TrainingRefused::packageArchived(),
            ! TrainingPackage::query()->whereKey($package->id)->onSaleAt($branch->id)->exists() => TrainingRefused::packageNotSoldAtBranch(),
            ! static::canTrainAt($trainer, $branch) => TrainingRefused::notATrainer(),
            $startsOn->lessThan($today) => TrainingRefused::startsInThePast(),
            default => null,
        };
    }

    /**
     * Whether the staff member is a trainer who works at the branch.
     */
    public static function canTrainAt(Staff $staff, Branch $branch): bool
    {
        return $staff->role === StaffRole::Trainer && ! $staff->trashed() && $staff->worksAt($branch);
    }

    /**
     * Cancel the pack: it owes nothing more and no more sessions are booked
     * on it. Money paid can then be refunded through Billing.
     *
     * @throws TrainingRefused
     */
    public function cancel(Staff $cancelledBy, string $reason): void
    {
        if ($this->cancelled_at !== null) {
            throw TrainingRefused::packAlreadyCancelled();
        }

        DB::transaction(function () use ($cancelledBy, $reason): void {
            $this->cancelled_at = CarbonImmutable::now();
            $this->cancelledBy()->associate($cancelledBy);
            $this->cancel_reason = $reason;
            $this->save();

            Activity::record(ActivityAction::TrainingPackCancelled, $this, $cancelledBy, $this->branch_id, [
                'package' => TrainingPackage::query()->acrossOrganizations()->withTrashed()->whereKey($this->training_package_id)->value('name'),
                'price' => $this->price,
                'reason' => $reason,
            ]);
        });
    }

    /**
     * Book a session with the pack's trainer, at a moment (UTC) for so many
     * minutes: by staff, or asked for by the member (by nobody), when it waits
     * for the trainer to confirm. See refusalToBook().
     *
     * @throws TrainingRefused
     */
    public function book(CarbonImmutable $startsAt, int $minutes, ?Staff $bookedBy, CarbonImmutable $now, ?string $note = null): TrainingSession
    {
        return DB::transaction(function () use ($startsAt, $minutes, $bookedBy, $now, $note): TrainingSession {
            $pack = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $refusal = $pack->refusalToBook($startsAt, $minutes, $bookedBy === null, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $session = new TrainingSession;
            $session->organization()->associate($this->organization_id);
            $session->pack()->associate($this);
            $session->member_id = $this->member_id;
            $session->trainer_staff_id = $this->trainer_staff_id;
            $session->starts_at = $startsAt->utc();
            $session->minutes = $minutes;
            $session->status = $bookedBy === null ? TrainingSessionStatus::Requested : TrainingSessionStatus::Booked;
            $session->requested_by_member = $bookedBy === null;
            $session->booked_by_staff_id = $bookedBy?->id;
            $session->note = $note;
            $session->save();

            $bookedBy === null ? TrainingSessionAsked::dispatch($session) : TrainingSessionBooked::dispatch($session);

            return $session;
        });
    }

    /**
     * Why a session can't be booked so, or null when it can: the pack must
     * still take bookings, have a session not used or held, and run on the
     * session's day (in the gym's time); the length must be one offered, the
     * trainer free then, and a member can't ask for a time already passed.
     */
    public function refusalToBook(CarbonImmutable $startsAt, int $minutes, bool $byTheMember, CarbonImmutable $now): ?TrainingRefused
    {
        $gym = Organization::query()->findOrFail($this->organization_id);
        $day = CarbonImmutable::parse($startsAt->setTimezone($gym->timezone)->toDateString());

        return match (true) {
            $this->cancelled_at !== null || ! $this->statusOn($gym->today())->canBook() => TrainingRefused::cannotBook(),
            $this->sessionsLeftToBook() < 1 => TrainingRefused::noSessionsLeft(),
            ! in_array($minutes, TrainingSession::LENGTHS, true) => TrainingRefused::unknownLength(),
            $day->lessThan($this->starts_on) || $day->greaterThan($this->ends_on) => TrainingRefused::outsideTheTrainingDays($this->starts_on->toDateString(), $this->ends_on->toDateString()),
            $byTheMember && $startsAt->lessThanOrEqualTo($now) => TrainingRefused::inThePast(),
            TrainingSession::query()->where('trainer_staff_id', $this->trainer_staff_id)->overlapping($startsAt, $startsAt->addMinutes($minutes))->exists() => TrainingRefused::trainerBusy(),
            default => null,
        };
    }

    /**
     * How many of its sessions were used: done or missed.
     */
    public function sessionsUsed(): int
    {
        return $this->sessions_used ?? $this->sessions()->whereIn('status', TrainingSessionStatus::using())->count();
    }

    /**
     * How many of its sessions are asked for or booked, still to happen.
     */
    public function sessionsHeld(): int
    {
        return $this->sessions_held ?? $this->sessions()->whereIn('status', TrainingSessionStatus::holding())->count();
    }

    /**
     * How many sessions are neither used nor held: what can still be booked.
     */
    public function sessionsLeftToBook(): int
    {
        return max(0, $this->sessions_count - $this->sessionsUsed() - $this->sessionsHeld());
    }

    /**
     * How many sessions are not yet used.
     */
    public function sessionsLeft(): int
    {
        return max(0, $this->sessions_count - $this->sessionsUsed());
    }

    /**
     * Where the pack stands on the day.
     */
    public function statusOn(CarbonImmutable $day): TrainingPackStatus
    {
        return match (true) {
            $this->cancelled_at !== null => TrainingPackStatus::Cancelled,
            $this->sessionsUsed() >= $this->sessions_count => TrainingPackStatus::UsedUp,
            $day->lessThan($this->starts_on) => TrainingPackStatus::Upcoming,
            $day->greaterThan($this->ends_on) => TrainingPackStatus::Expired,
            default => TrainingPackStatus::Active,
        };
    }

    /**
     * The package's name, even if it has been archived since.
     */
    public function packageName(): string
    {
        return (string) TrainingPackage::query()->acrossOrganizations()->withTrashed()->whereKey($this->training_package_id)->value('name');
    }

    /**
     * With the sessions used and held counted, so lists don't count per pack.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withSessionCounts(Builder $query): void
    {
        $query->withCount([
            'sessions as sessions_used' => fn (Builder $sessions) => $sessions->whereIn('status', TrainingSessionStatus::using()),
            'sessions as sessions_held' => fn (Builder $sessions) => $sessions->whereIn('status', TrainingSessionStatus::holding()),
        ]);
    }

    /**
     * Packs not cancelled.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notCancelled(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    /**
     * The packs the staff member may see: sold at their branches, and only
     * those they train for a trainer.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();

        $query->when($branchIds !== null, fn (Builder $query) => $query->whereIn('branch_id', $branchIds))
            ->when($staff->role === StaffRole::Trainer, fn (Builder $query) => $query->where('trainer_staff_id', $staff->id));
    }

    /**
     * Packs the trainer trains.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function trainedBy(Builder $query, Staff $trainer): void
    {
        $query->where('trainer_staff_id', $trainer->id);
    }

    /** @return HasMany<TrainingSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(TrainingSession::class);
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

    /** @return BelongsTo<TrainingPackage, $this> */
    public function package(): BelongsTo
    {
        return $this->belongsTo(TrainingPackage::class, 'training_package_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /**
     * The branch it was sold at, where the member trains.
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
            'sessions_count' => 'integer',
            'sold_in_app' => 'boolean',
            'starts_on' => 'immutable_date',
            'ends_on' => 'immutable_date',
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}

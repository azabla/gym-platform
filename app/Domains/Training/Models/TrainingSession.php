<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Rules\KeepsItsFees;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Shared\Money\Currency;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Events\TrainingSessionBooked;
use App\Domains\Training\Events\TrainingSessionCancelled;
use App\Domains\Training\Events\TrainingSessionDeclined;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Policies\TrainingSessionPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\TrainingSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A session of a member's training pack with its trainer (ADR 0052), at a
 * time stored in UTC. Booked by staff (or asked for by the member), then
 * marked done or no-show, both of which use up one of the pack's sessions
 * and earn the trainer their rate, fixed then, or cancelled, which gives it
 * back.
 *
 * @property CarbonImmutable $starts_at
 * @property TrainingSessionStatus $status
 * @property CarbonImmutable|null $marked_at
 * @property CarbonImmutable|null $cancelled_at
 */
#[UseFactory(TrainingSessionFactory::class)]
#[UsePolicy(TrainingSessionPolicy::class)]
class TrainingSession extends Model
{
    /** @use HasFactory<TrainingSessionFactory> */
    use BelongsToOrganization, HasFactory, KeepsItsFees;

    /** The session lengths staff choose from, in minutes. */
    public const LENGTHS = [30, 45, 60, 90, 120];

    /**
     * Mark the session done: the member came, and it uses up a session.
     *
     * @throws TrainingRefused
     */
    public function markDone(Staff $by, CarbonImmutable $now): void
    {
        $this->mark(TrainingSessionStatus::Done, $by, $now);
    }

    /**
     * Mark the session a no-show: the member didn't come, and it still uses
     * up a session.
     *
     * @throws TrainingRefused
     */
    public function markNoShow(Staff $by, CarbonImmutable $now): void
    {
        $this->mark(TrainingSessionStatus::NoShow, $by, $now);
    }

    /**
     * Why the session can't be marked done or no-show now, or null when it
     * can: only a booked session, once it has started.
     */
    public function refusalToMark(CarbonImmutable $now): ?TrainingRefused
    {
        return match (true) {
            $this->status !== TrainingSessionStatus::Booked => TrainingRefused::sessionNotBooked(),
            $this->starts_at->greaterThan($now) => TrainingRefused::sessionNotStarted(),
            default => null,
        };
    }

    /**
     * Cancel the session, giving its session back to the pack. Staff cancel
     * any booked or asked-for session; the member only in time (GymRules).
     * Where the gym may charge for it, cancel through Billing's MissedFees
     * (ADR 0087).
     *
     * @param  bool  $agreedToPay  whether the member pays the fee for cancelling late
     *
     * @throws TrainingRefused
     */
    public function cancel(?Staff $by, CarbonImmutable $now, bool $agreedToPay = false): void
    {
        DB::transaction(function () use ($by, $now, $agreedToPay): void {
            $session = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $refusal = $session->refusalToCancel($by === null && ! $agreedToPay, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $this->forceFill([
                'status' => TrainingSessionStatus::Cancelled,
                'cancelled_at' => $now->utc(),
                'cancelled_by_staff_id' => $by?->id,
            ])->save();

            TrainingSessionCancelled::dispatch($this, $by === null);
        });
    }

    /**
     * Confirm a session the member asked for: it is booked.
     *
     * @throws TrainingRefused
     */
    public function confirm(Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($by, $now): void {
            $session = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $refusal = $session->refusalToAnswer($now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $this->forceFill(['status' => TrainingSessionStatus::Booked, 'booked_by_staff_id' => $by->id])->save();

            TrainingSessionBooked::dispatch($this);
        });
    }

    /**
     * Decline a session the member asked for, giving its session back.
     *
     * @throws TrainingRefused
     */
    public function decline(Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($by, $now): void {
            $session = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();

            if ($session->status !== TrainingSessionStatus::Requested) {
                throw TrainingRefused::notAskedFor();
            }

            $this->forceFill([
                'status' => TrainingSessionStatus::Declined,
                'cancelled_at' => $now->utc(),
                'cancelled_by_staff_id' => $by->id,
            ])->save();

            TrainingSessionDeclined::dispatch($this);
        });
    }

    /**
     * Why the session the member asked for can't be confirmed, or null when it
     * can: it must still be asked for, and not yet started.
     */
    public function refusalToAnswer(CarbonImmutable $now): ?TrainingRefused
    {
        return match (true) {
            $this->status !== TrainingSessionStatus::Requested => TrainingRefused::notAskedFor(),
            $this->starts_at->lessThanOrEqualTo($now) => TrainingRefused::inThePast(),
            default => null,
        };
    }

    /**
     * The booked sessions at the gym whose member is due a reminder now, when
     * its owners want one (GymRules). One booked or confirmed after that
     * moment is reminded of two hours before instead.
     *
     * @return Collection<int, self>
     */
    public static function remindersDue(Organization $gym, CarbonImmutable $now): Collection
    {
        $hours = GymRules::of($gym)->session_reminder_hours;

        if ($hours === null) {
            return new Collection;
        }

        return self::query()
            ->where('status', TrainingSessionStatus::Booked)
            ->whereNull('reminded_at')
            ->where('starts_at', '>', $now->utc())
            ->where('starts_at', '<=', $now->addHours($hours)->utc())
            ->where(fn (Builder $query) => $query
                ->whereRaw('updated_at <= starts_at - make_interval(hours => ?)', [$hours])
                ->orWhere('starts_at', '<=', $now->addHours(GymRules::REMIND_LATE_BOOKERS_HOURS)->utc()))
            ->get();
    }

    /**
     * Note that the member was reminded.
     */
    public function markReminded(CarbonImmutable $now): void
    {
        $this->forceFill(['reminded_at' => $now->utc()])->save();
    }

    /**
     * Until when the member may cancel it in the app once it is booked (GymRules).
     */
    public function cancelUntil(): CarbonImmutable
    {
        return $this->starts_at->subHours($this->cancelHours());
    }

    public function freeToCancelUntil(): CarbonImmutable
    {
        return $this->cancelUntil();
    }

    protected function isBookedAt(CarbonImmutable $now): bool
    {
        return $this->status === TrainingSessionStatus::Booked && $this->starts_at->greaterThan($now);
    }

    protected function feesBranchId(): int
    {
        return (int) $this->pack?->branch_id;
    }

    protected static function lateCancelRule(): GymRule
    {
        return GymRule::SessionLateCancelFee;
    }

    protected static function noShowRule(): GymRule
    {
        return GymRule::SessionNoShowFee;
    }

    private function cancelHours(): int
    {
        return GymRules::at($this->feesBranchId(), $this->organization_id)->session_cancel_hours;
    }

    /**
     * Why the session can't be cancelled now, or null when it can.
     */
    public function refusalToCancel(bool $byTheMember, CarbonImmutable $now): ?TrainingRefused
    {
        return match (true) {
            ! $this->status->holdsASession() => TrainingRefused::sessionNotBooked(),
            $byTheMember && $this->status === TrainingSessionStatus::Booked && $now->greaterThan($this->cancelUntil()) => TrainingRefused::tooLateToCancel($this->cancelHours()),
            default => null,
        };
    }

    /**
     * What the trainer earned for the session, fixed when it was marked; null
     * before then, or when the trainer had no rate.
     */
    public function earned(): ?Money
    {
        return $this->earned_minor === null ? null : Money::ofMinor((int) $this->earned_minor, Currency::from((string) $this->currency));
    }

    /**
     * What each trainer earned for the sessions starting within the moments,
     * keyed by trainer id: sessions completed, no-shows and the money. Only
     * sessions of training at the branches, when branches are given.
     *
     * @param  list<int>|null  $branchIds
     * @return array<int, array{completed: int, no_shows: int, earned: Money}>
     */
    public static function earningsBetween(CarbonImmutable $from, CarbonImmutable $until, ?array $branchIds = null): array
    {
        $rows = static::query()
            ->startingBetween($from, $until)
            ->whereIn('status', TrainingSessionStatus::using())
            ->when($branchIds !== null, fn (Builder $query) => $query->whereHas('pack', fn (Builder $packs) => $packs->whereIn('branch_id', $branchIds)))
            ->groupBy('trainer_staff_id')
            ->selectRaw('trainer_staff_id')
            ->selectRaw('COUNT(*) FILTER (WHERE status = ?) AS completed', [TrainingSessionStatus::Done->value])
            ->selectRaw('COUNT(*) FILTER (WHERE status = ?) AS no_shows', [TrainingSessionStatus::NoShow->value])
            ->selectRaw('COALESCE(SUM(earned_minor), 0) AS earned_minor')
            ->toBase()
            ->get();

        $earnings = [];

        foreach ($rows as $row) {
            $earnings[(int) $row->trainer_staff_id] = [
                'completed' => (int) $row->completed,
                'no_shows' => (int) $row->no_shows,
                'earned' => Money::ofMinor((int) $row->earned_minor),
            ];
        }

        return $earnings;
    }

    /**
     * When the session ends.
     */
    public function endsAt(): CarbonImmutable
    {
        return $this->starts_at->addMinutes($this->minutes);
    }

    /**
     * Sessions that overlap the time, holding a session (asked for or booked).
     * Moments are compared in UTC, as they are stored.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function overlapping(Builder $query, CarbonImmutable $startsAt, CarbonImmutable $endsAt): void
    {
        $query->whereIn('status', TrainingSessionStatus::holding())
            ->where('starts_at', '<', $endsAt->utc())
            ->whereRaw('starts_at + make_interval(mins => minutes) > ?', [$startsAt->utc()]);
    }

    /**
     * The sessions the staff member may see: of training sold at their
     * branches, and only their own for a trainer.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seenBy(Builder $query, Staff $staff): void
    {
        $branchIds = $staff->limitedToBranchIds();

        $query->when($branchIds !== null, fn (Builder $query) => $query->whereHas('pack', fn (Builder $packs) => $packs->whereIn('branch_id', $branchIds)))
            ->when($staff->role === StaffRole::Trainer, fn (Builder $query) => $query->where('trainer_staff_id', $staff->id));
    }

    /**
     * Sessions starting within the moments, from the first up to the second.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function startingBetween(Builder $query, CarbonImmutable $from, CarbonImmutable $until): void
    {
        $query->where('starts_at', '>=', $from->utc())->where('starts_at', '<', $until->utc());
    }

    /**
     * @throws TrainingRefused
     */
    private function mark(TrainingSessionStatus $status, Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($status, $by, $now): void {
            $session = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $refusal = $session->refusalToMark($now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $earned = TrainerRate::earnedFor($this->pack()->firstOrFail());

            $this->forceFill([
                'status' => $status,
                'marked_at' => $now->utc(),
                'marked_by_staff_id' => $by->id,
                'earned_minor' => $earned?->minor,
                'currency' => $earned?->currency->value,
            ])->save();
        });
    }

    /** @return BelongsTo<TrainingPack, $this> */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(TrainingPack::class, 'training_pack_id');
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function trainer(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'trainer_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function bookedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'booked_by_staff_id')->withTrashed();
    }

    /** @return BelongsTo<Staff, $this> */
    public function markedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'marked_by_staff_id')->withTrashed();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'minutes' => 'integer',
            'status' => TrainingSessionStatus::class,
            'requested_by_member' => 'boolean',
            'marked_at' => 'immutable_datetime',
            'earned_minor' => 'integer',
            'cancelled_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
            'late_cancel_fee_minor' => 'integer',
            'no_show_fee_minor' => 'integer',
        ];
    }
}

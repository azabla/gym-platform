<?php

declare(strict_types=1);

namespace App\Domains\Training\Models;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Exceptions\TrainingRefused;
use App\Domains\Training\Policies\TrainingSessionPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\TrainingSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A session of a member's training pack with its trainer (ADR 0052), at a
 * time stored in UTC. Booked by staff (or asked for by the member), then
 * marked done or no-show, both of which use up one of the pack's sessions,
 * or cancelled, which gives it back.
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
    use BelongsToOrganization, HasFactory;

    /** How long before a session a member may still cancel it themselves. */
    public const MEMBER_CANCELS_HOURS_BEFORE = 12;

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
     * any booked or asked-for session; the member only up to 12 hours before.
     *
     * @throws TrainingRefused
     */
    public function cancel(?Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($by, $now): void {
            $session = static::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            $refusal = $session->refusalToCancel($by === null, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $this->forceFill([
                'status' => TrainingSessionStatus::Cancelled,
                'cancelled_at' => $now,
                'cancelled_by_staff_id' => $by?->id,
            ])->save();
        });
    }

    /**
     * Why the session can't be cancelled now, or null when it can.
     */
    public function refusalToCancel(bool $byTheMember, CarbonImmutable $now): ?TrainingRefused
    {
        return match (true) {
            ! $this->status->holdsASession() => TrainingRefused::sessionNotBooked(),
            $byTheMember && $this->status === TrainingSessionStatus::Booked && $now->addHours(self::MEMBER_CANCELS_HOURS_BEFORE)->greaterThan($this->starts_at) => TrainingRefused::tooLateToCancel(self::MEMBER_CANCELS_HOURS_BEFORE),
            default => null,
        };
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

            $this->forceFill([
                'status' => $status,
                'marked_at' => $now,
                'marked_by_staff_id' => $by->id,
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
            'cancelled_at' => 'immutable_datetime',
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Events\ClassPlaceMarked;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A member's place in a class (ADR 0055): booked, or waiting while the class
 * is full, then attended or no-show, or cancelled. A member cancels in the
 * app up to two hours before; staff any time before it starts. A booked place
 * given up goes to the first member waiting.
 *
 * @property ClassBookingStatus $status
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $marked_at
 */
class ClassBooking extends Model
{
    use BelongsToOrganization;

    /** How long before a class a member may still cancel their place in the app. */
    public const MEMBER_CANCELS_HOURS_BEFORE = 2;

    /**
     * Give up the place: by staff, or by the member (nobody). A booked place
     * goes to the first member waiting.
     *
     * @throws ClassRefused
     */
    public function cancel(?Staff $by, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($by, $now): void {
            $groupClass = GroupClass::query()->whereKey($this->group_class_id)->lockForUpdate()->firstOrFail();
            $refusal = $this->refresh()->refusalToCancel($groupClass, $by === null, $now);

            if ($refusal !== null) {
                throw $refusal;
            }

            $wasBooked = $this->status === ClassBookingStatus::Booked;
            $this->forceFill(['status' => ClassBookingStatus::Cancelled, 'cancelled_at' => $now->utc()])->save();

            if ($wasBooked) {
                $groupClass->fillPlaces();
            }
        });
    }

    /**
     * Why the place can't be given up now, or null when it can: it must be
     * booked or waiting, the class not started, and a member cancelling a
     * booked place must do it at least two hours before.
     */
    public function refusalToCancel(GroupClass $groupClass, bool $byTheMember, CarbonImmutable $now): ?ClassRefused
    {
        return match (true) {
            ! in_array($this->status, [ClassBookingStatus::Booked, ClassBookingStatus::Waiting], true) => ClassRefused::notBooked(),
            $groupClass->starts_at->lessThanOrEqualTo($now) => ClassRefused::alreadyStarted(),
            $byTheMember && $this->status === ClassBookingStatus::Booked && $now->addHours(self::MEMBER_CANCELS_HOURS_BEFORE)->greaterThan($groupClass->starts_at) => ClassRefused::tooLateToCancel(self::MEMBER_CANCELS_HOURS_BEFORE),
            default => null,
        };
    }

    /**
     * Mark whether the member came: attended or no-show, once the class has
     * started; it can be changed back and forth.
     *
     * @throws ClassRefused
     */
    public function mark(ClassBookingStatus $status, Staff $by, CarbonImmutable $now): void
    {
        $refusal = $this->refusalToMark($this->groupClass()->firstOrFail(), $now);

        if ($refusal !== null || ! in_array($status, [ClassBookingStatus::Attended, ClassBookingStatus::NoShow], true)) {
            throw $refusal ?? ClassRefused::notBooked();
        }

        $this->forceFill(['status' => $status, 'marked_at' => $now->utc(), 'marked_by_staff_id' => $by->id])->save();

        ClassPlaceMarked::dispatch($this);
    }

    /**
     * Why it can't be marked now, or null when it can: a place taken in a
     * class not cancelled that has started.
     */
    public function refusalToMark(GroupClass $groupClass, CarbonImmutable $now): ?ClassRefused
    {
        return match (true) {
            ! in_array($this->status->value, ClassBookingStatus::takingAPlace(), true) => ClassRefused::notBooked(),
            $groupClass->cancelled_at !== null => ClassRefused::alreadyCancelled(),
            $groupClass->starts_at->greaterThan($now) => ClassRefused::notStartedYet(),
            default => null,
        };
    }

    /** @return BelongsTo<ClassPass, $this> */
    public function classPass(): BelongsTo
    {
        return $this->belongsTo(ClassPass::class);
    }

    /**
     * What the place was booked with: the member's plan, or this pass's name
     * (ADR 0057).
     */
    public function bookedWith(): string
    {
        return $this->class_pass_id === null ? __('Plan') : (string) $this->classPass?->typeName();
    }

    /** @return BelongsTo<GroupClass, $this> */
    public function groupClass(): BelongsTo
    {
        return $this->belongsTo(GroupClass::class);
    }

    /** @return BelongsTo<Member, $this> */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class)->withTrashed();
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
            'status' => ClassBookingStatus::class,
            'cancelled_at' => 'immutable_datetime',
            'marked_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
        ];
    }
}

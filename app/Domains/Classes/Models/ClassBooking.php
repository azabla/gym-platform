<?php

declare(strict_types=1);

namespace App\Domains\Classes\Models;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Events\ClassPlaceMarked;
use App\Domains\Classes\Exceptions\ClassRefused;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Rules\KeepsItsFees;
use App\Domains\Organizations\Tenancy\BelongsToOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A member's place in a class (ADR 0055): booked, or waiting while the class
 * is full, then attended or no-show, or cancelled. A member cancels in the
 * app until the gym's hours before (GymRules); staff any time before it starts. A booked place
 * given up goes to the first member waiting.
 *
 * @property int $organization_id
 * @property ClassBookingStatus $status
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable|null $marked_at
 */
class ClassBooking extends Model
{
    use BelongsToOrganization, KeepsItsFees;

    /**
     * Give up the place: by staff, or by the member (nobody). A booked place
     * goes to the first member waiting. Where the gym may charge for it,
     * cancel through Billing's MissedFees (ADR 0087).
     *
     * @param  bool  $agreedToPay  whether the member pays the fee for cancelling late
     *
     * @throws ClassRefused
     */
    public function cancel(?Staff $by, CarbonImmutable $now, bool $agreedToPay = false): void
    {
        DB::transaction(function () use ($by, $now, $agreedToPay): void {
            $groupClass = GroupClass::query()->whereKey($this->group_class_id)->lockForUpdate()->firstOrFail();
            $refusal = $this->refresh()->refusalToCancel($groupClass, $by === null && ! $agreedToPay, $now);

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
     * booked place must do it in time (GymRules).
     */
    public function refusalToCancel(GroupClass $groupClass, bool $byTheMember, CarbonImmutable $now): ?ClassRefused
    {
        return match (true) {
            ! in_array($this->status, [ClassBookingStatus::Booked, ClassBookingStatus::Waiting], true) => ClassRefused::notBooked(),
            $groupClass->starts_at->lessThanOrEqualTo($now) => ClassRefused::alreadyStarted(),
            $byTheMember && $this->status === ClassBookingStatus::Booked && $now->greaterThan($groupClass->cancelUntil()) => ClassRefused::tooLateToCancel(GymRules::at($groupClass->branch_id, $this->organization_id)->class_cancel_hours),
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

    /**
     * The places booked at the gym whose member is due a reminder now, when
     * its owners want one (GymRules). Someone who booked after that moment,
     * or was given a place then, is reminded two hours before instead.
     *
     * @return Collection<int, self>
     */
    public static function remindersDue(Organization $gym, CarbonImmutable $now): Collection
    {
        $hours = GymRules::of($gym)->class_reminder_hours;

        if ($hours === null) {
            return new Collection;
        }

        return self::query()
            ->select('class_bookings.*')
            ->join('group_classes', 'group_classes.id', '=', 'class_bookings.group_class_id')
            ->where('class_bookings.status', ClassBookingStatus::Booked)
            ->whereNull('class_bookings.reminded_at')
            ->whereNull('group_classes.cancelled_at')
            ->where('group_classes.starts_at', '>', $now->utc())
            ->where('group_classes.starts_at', '<=', $now->addHours($hours)->utc())
            ->where(fn (Builder $query) => $query
                ->whereRaw('class_bookings.updated_at <= group_classes.starts_at - make_interval(hours => ?)', [$hours])
                ->orWhere('group_classes.starts_at', '<=', $now->addHours(GymRules::REMIND_LATE_BOOKERS_HOURS)->utc()))
            ->with(['member', 'groupClass'])
            ->get();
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

    public function freeToCancelUntil(): CarbonImmutable
    {
        return $this->groupClass?->cancelUntil() ?? CarbonImmutable::now();
    }

    protected function isBookedAt(CarbonImmutable $now): bool
    {
        return $this->status === ClassBookingStatus::Booked && $this->groupClass?->starts_at->greaterThan($now) === true;
    }

    protected function feesBranchId(): int
    {
        return (int) $this->groupClass?->branch_id;
    }

    protected static function lateCancelRule(): GymRule
    {
        return GymRule::ClassLateCancelFee;
    }

    protected static function noShowRule(): GymRule
    {
        return GymRule::ClassNoShowFee;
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
            'late_cancel_fee_minor' => 'integer',
            'no_show_fee_minor' => 'integer',
        ];
    }
}

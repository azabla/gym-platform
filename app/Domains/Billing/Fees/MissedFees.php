<?php

declare(strict_types=1);

namespace App\Domains\Billing\Fees;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\MissedFeeKind;
use App\Domains\Billing\Exceptions\FeeRefused;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\MissedFee;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Charges members for cancelling late and not coming (ADR 0087), each with
 * an ordinary invoice raised by no staff member. How much is asked of the
 * place or the session, which keeps the fees it was booked with.
 */
final class MissedFees
{
    /** Days to pay the invoice in. */
    public const DUE_AFTER_DAYS = 7;

    /**
     * Cancel a place or a session as the member, free while there is time,
     * and otherwise for the fee, when they agreed to the amount.
     *
     * @param  Money|null  $agreed  the fee they were shown
     *
     * @throws FeeRefused when it costs something else than they agreed to
     */
    public static function cancelAsTheMember(ClassBooking|TrainingSession $booked, ?Money $agreed, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($booked, $agreed, $now): void {
            self::lock($booked);
            $fee = $booked->feeToCancelAt($now);

            if ($fee !== null && ($agreed === null || ! $fee->equals($agreed))) {
                throw FeeRefused::notAgreed($fee);
            }

            $booked->cancel(null, $now, agreedToPay: $fee !== null);

            if ($fee !== null) {
                self::charge($booked, MissedFeeKind::LateCancel, $fee);
            }
        });
    }

    /**
     * Cancel a place or a session as staff, who may leave a late fee off.
     */
    public static function cancelAsStaff(ClassBooking|TrainingSession $booked, Staff $by, bool $charge, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($booked, $by, $charge, $now): void {
            self::lock($booked);
            $fee = $booked->feeToCancelAt($now);
            $booked->cancel($by, $now);

            if ($fee === null) {
                return;
            }

            $charge ? self::charge($booked, MissedFeeKind::LateCancel, $fee) : self::leaveOff($booked, $fee, $by);
        });
    }

    /**
     * Raise the invoice of a fee, unless the member was archived since.
     */
    private static function charge(ClassBooking|TrainingSession $booked, MissedFeeKind $kind, Money $fee): void
    {
        $member = Member::query()->withTrashed()->findOrFail($booked->member_id);

        if ($member->trashed()) {
            return;
        }

        $today = Organization::query()->findOrFail($booked->organization_id)->today();
        $invoice = Invoice::raise(null, $member, self::branchOf($booked), [
            ['description' => self::inWords($booked, $kind, $member->messageLanguage()->value), 'quantity' => 1, 'unit_price' => $fee],
        ], $today->addDays(self::DUE_AFTER_DAYS));

        self::keep($booked, $kind, $fee, ['invoice_id' => $invoice->id]);
    }

    private static function leaveOff(ClassBooking|TrainingSession $booked, Money $fee, Staff $by): void
    {
        $missed = self::keep($booked, MissedFeeKind::LateCancel, $fee, ['left_off_by_staff_id' => $by->id]);

        Activity::record(ActivityAction::MissedFeeLeftOff, $missed, $by, self::branchOf($booked)->id, [
            'member' => Member::query()->withTrashed()->findOrFail($booked->member_id)->full_name,
            'for' => self::inWords($booked, MissedFeeKind::LateCancel, 'en'),
            'fee' => $fee,
        ]);
    }

    /**
     * @param  array<string, int>  $howItEnded
     */
    private static function keep(ClassBooking|TrainingSession $booked, MissedFeeKind $kind, Money $fee, array $howItEnded): MissedFee
    {
        $missed = new MissedFee;
        $missed->forceFill([
            'organization_id' => $booked->organization_id,
            $booked instanceof ClassBooking ? 'class_booking_id' : 'training_session_id' => $booked->id,
            'kind' => $kind,
            'amount' => $fee,
            ...$howItEnded,
        ])->save();

        return $missed;
    }

    /**
     * "Late cancel: Yoga, Tue 5 Jan 18:00", in the language given.
     */
    private static function inWords(ClassBooking|TrainingSession $booked, MissedFeeKind $kind, string $language): string
    {
        if ($booked instanceof ClassBooking) {
            $class = $booked->groupClass()->with('classType')->firstOrFail();
            [$what, $startsAt] = [(string) $class->classType?->name, $class->starts_at];
        } else {
            [$what, $startsAt] = [__('Training with :trainer', ['trainer' => (string) $booked->trainer()->first()?->user?->name], $language), $booked->starts_at];
        }

        $local = $startsAt->setTimezone(Organization::query()->findOrFail($booked->organization_id)->timezone);

        return __($kind === MissedFeeKind::LateCancel ? 'Late cancel: :what, :when' : 'Didn\'t come: :what, :when', [
            'what' => $what,
            'when' => ReadableDate::dayOfWeek($local, $language).' '.$local->format('H:i'),
        ], $language);
    }

    private static function branchOf(ClassBooking|TrainingSession $booked): Branch
    {
        return Branch::query()->findOrFail($booked instanceof ClassBooking ? $booked->groupClass()->firstOrFail()->branch_id : $booked->pack()->firstOrFail()->branch_id);
    }

    /**
     * As cancelling and marking lock it, so nothing changes in between.
     */
    private static function lock(ClassBooking|TrainingSession $booked): void
    {
        $booked instanceof ClassBooking
            ? GroupClass::query()->whereKey($booked->group_class_id)->lockForUpdate()->firstOrFail()
            : TrainingSession::query()->whereKey($booked->id)->lockForUpdate()->firstOrFail();

        $booked->refresh();
    }
}

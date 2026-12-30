<?php

declare(strict_types=1);

namespace App\Domains\Billing\Fees;

use App\Domains\Activity\Activity;
use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Billing\Enums\MissedFeeKind;
use App\Domains\Billing\Exceptions\FeeRefused;
use App\Domains\Billing\Exceptions\InvoiceRefused;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\MissedFee;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainingSessionStatus;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Charges members for cancelling late and not coming (ADR 0087), each with
 * an ordinary invoice raised by no staff member. How much is asked of the
 * place or the session, which keeps the fees it was booked with.
 */
final class MissedFees
{
    /** Days to pay the invoice in. */
    public const DUE_AFTER_DAYS = 7;

    /** Minutes staff have to put a no-show right before it is charged. */
    public const CHARGED_AFTER_MINUTES = 60;

    /** Days after which a no-show not charged yet, as at a paused gym, never is. */
    public const CHARGED_WITHIN_DAYS = 7;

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
     * Charge the members marked a no-show an hour ago or more, at the gym,
     * each place and session once. One that fails doesn't hold up the rest.
     *
     * @return array{charged: int, failed: int}
     */
    public static function chargeNoShows(Organization $gym, CarbonImmutable $now): array
    {
        $done = ['charged' => 0, 'failed' => 0];

        if (! app(Packages::class)->includes(Feature::Invoices, $gym)) {
            return $done;
        }

        $due = [
            ...self::notChargedYet(ClassBooking::query()->where('status', ClassBookingStatus::NoShow), 'class_booking_id', $now),
            ...self::notChargedYet(TrainingSession::query()->where('status', TrainingSessionStatus::NoShow), 'training_session_id', $now),
        ];

        foreach ($due as $booked) {
            try {
                $done['charged'] += self::chargeNoShow($booked, $now) ? 1 : 0;
            } catch (Throwable $exception) {
                report($exception);
                $done['failed']++;
            }
        }

        return $done;
    }

    /**
     * The member owes no fee after all, as they came or the gym cancelled the
     * class: cancel its invoice. One something is paid on, or that staff
     * cancelled already, is left to them.
     */
    public static function takeBack(ClassBooking $booking, string $reason): void
    {
        $invoice = MissedFee::query()->where('class_booking_id', $booking->id)->whereNotNull('invoice_id')->with('invoice')->first()?->invoice;

        try {
            $invoice?->cancel(null, $reason);
        } catch (InvoiceRefused) {
            return;
        }
    }

    /**
     * Take back the fees of everyone who cancelled late a class the gym then
     * cancelled itself.
     */
    public static function takeBackAllOf(GroupClass $groupClass, string $reason): void
    {
        $groupClass->bookings()
            ->whereIn('id', MissedFee::query()->select('class_booking_id')->whereNotNull('class_booking_id')->whereNotNull('invoice_id'))
            ->get()
            ->each(fn (ClassBooking $booking) => self::takeBack($booking, $reason));
    }

    /**
     * @template T of ClassBooking|TrainingSession
     *
     * @param  Builder<T>  $noShows
     * @return list<T>
     */
    private static function notChargedYet(Builder $noShows, string $column, CarbonImmutable $now): array
    {
        return $noShows
            ->whereNotNull('no_show_fee_minor')
            ->whereBetween('marked_at', [$now->subDays(self::CHARGED_WITHIN_DAYS)->utc(), $now->subMinutes(self::CHARGED_AFTER_MINUTES)->utc()])
            ->whereHas('member')
            ->whereNotIn('id', MissedFee::query()->select($column)->whereNotNull($column))
            ->orderBy('id')
            ->get()
            ->values()
            ->all();
    }

    private static function chargeNoShow(ClassBooking|TrainingSession $booked, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($booked, $now): bool {
            self::lock($booked);
            $fee = $booked->noShowFee();
            $stillDue = in_array($booked->status, [ClassBookingStatus::NoShow, TrainingSessionStatus::NoShow], true)
                && $booked->marked_at?->lessThanOrEqualTo($now->subMinutes(self::CHARGED_AFTER_MINUTES)) === true
                && MissedFee::query()->where($booked instanceof ClassBooking ? 'class_booking_id' : 'training_session_id', $booked->id)->doesntExist();

            return $fee !== null && $stillDue && self::charge($booked, MissedFeeKind::NoShow, $fee);
        });
    }

    /**
     * Raise the invoice of a fee, unless the member is archived or being
     * erased by then. Returns whether it was raised.
     */
    private static function charge(ClassBooking|TrainingSession $booked, MissedFeeKind $kind, Money $fee): bool
    {
        $member = Member::query()->withTrashed()->findOrFail($booked->member_id);

        if ($member->trashed() || $member->isBeingErased()) {
            return false;
        }

        $today = Organization::query()->findOrFail($booked->organization_id)->today();
        $invoice = Invoice::raise(null, $member, self::branchOf($booked), [
            ['description' => self::inWords($booked, $kind, $member->messageLanguage()->value), 'quantity' => 1, 'unit_price' => $fee],
        ], $today->addDays(self::DUE_AFTER_DAYS));

        self::keep($booked, $kind, $fee, ['invoice_id' => $invoice->id]);

        return true;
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
     * So that it isn't cancelled or marked in between: the class first, as
     * cancelling a place locks it.
     */
    private static function lock(ClassBooking|TrainingSession $booked): void
    {
        if ($booked instanceof ClassBooking) {
            GroupClass::query()->whereKey($booked->group_class_id)->lockForUpdate()->firstOrFail();
        }

        $booked->newQuery()->whereKey($booked->id)->lockForUpdate()->firstOrFail();

        $booked->refresh();
    }
}

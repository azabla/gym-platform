<?php

namespace App\Listeners;

use App\Domains\Attendance\Access\CheckInsAsVisits;
use App\Domains\Attendance\Events\CheckInAllowed;
use App\Domains\Attendance\Events\CheckInDenied;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Events\InvoiceRaised;
use App\Domains\Billing\Events\PartsAgreed;
use App\Domains\Billing\Events\PaymentLinkSentToMember;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Events\PlanChanged;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Events\ClassPlaceGiven;
use App\Domains\Classes\Events\ClassPlaceMarked;
use App\Domains\Classes\Events\GroupClassCancelled;
use App\Domains\Classes\Events\GroupClassChanged;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Events\MembershipFrozen as MembershipWasFrozen;
use App\Domains\Memberships\Events\PromoCodeGivenToMember;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Visits\Visits;
use App\Domains\Organizations\Events\BranchClosureScheduled;
use App\Domains\Organizations\Events\BranchClosureTakenBack;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Training\Events\ProgressGoalReached;
use App\Domains\Training\Events\TrainingSessionBooked;
use App\Domains\Training\Events\TrainingSessionCancelled;
use App\Domains\Training\Events\TrainingSessionDeclined;
use App\Notifications\BranchClosureMessages;
use App\Notifications\ClassCancelledByTheGym;
use App\Notifications\ClassChanged;
use App\Notifications\ClassPlaceForYou;
use App\Notifications\InvoiceSent;
use App\Notifications\MembershipFrozen;
use App\Notifications\PartsAgreedWithYou;
use App\Notifications\PaymentLinkSent;
use App\Notifications\PaymentSucceeded;
use App\Notifications\PlanChangedForYou;
use App\Notifications\ProgressGoalReachedForYou;
use App\Notifications\PromoCodeGiven;
use App\Notifications\ReferralRewarded;
use App\Notifications\TrainingSessionBookedForYou;
use App\Notifications\TrainingSessionCancelledByTheGym;
use App\Notifications\TrainingSessionDeclinedForYou;
use App\Notifications\VisitDenied;
use App\Notifications\VisitsRunningLow;
use Closure;

/**
 * Tells members what happened to them at a gym (ADR 0012): a payment
 * recorded, a freeze, a check-in turned away, a visit pack running low (ADR
 * 0016), their branch closing soon (ADR 0037). The domains only announce events; this is where they become messages. Each runs at the event's gym,
 * because it may run after the request's gym is gone, such as for a
 * payment confirmed by Chapa. Laravel finds the handle methods by the event
 * each takes.
 */
final class TellTheMember
{
    /** How soon a closure must start for members to hear of it when it is added. */
    public const TELL_CLOSURES_DAYS_AHEAD = 14;

    public function __construct(
        private CurrentOrganization $currentOrganization,
        private Visits $visits,
        private CheckInsAsVisits $checkIns,
    ) {}

    public function handlePaymentRecorded(PaymentRecorded $event): void
    {
        $payment = $event->payment;

        // Money brought in by an import was paid long ago: telling every imported member would flood them (ADR 0044).
        // A walk-in's sale at the desk shop names no member to tell (ADR 0073).
        if ($payment->type !== PaymentType::Payment || ! $payment->method->isMoneyTaken() || $payment->member_id === null) {
            return;
        }

        $this->atTheGym($payment->organization_id, fn () => $payment->member()->firstOrFail()->notify(PaymentSucceeded::for($payment)));
    }

    /**
     * An invoice raised to the member (ADR 0071): they are told what they owe.
     */
    public function handleInvoiceRaised(InvoiceRaised $event): void
    {
        $invoice = $event->invoice;

        $this->atTheGym($invoice->organization_id, fn () => $invoice->member()->firstOrFail()->notify(InvoiceSent::for($invoice)));
    }

    public function handlePlanChanged(PlanChanged $event): void
    {
        $this->atTheGym($event->to->organization_id, fn () => $event->to->member()->firstOrFail()->notify(
            PlanChangedForYou::for($event->from, $event->to, $event->credit, $event->classesCancelled),
        ));
    }

    public function handlePartsAgreed(PartsAgreed $event): void
    {
        $agreement = $event->agreement;

        $this->atTheGym($agreement->organization_id, fn () => $agreement->member()->firstOrFail()->notify(PartsAgreedWithYou::for($agreement)));
    }

    public function handlePromoCodeGivenToMember(PromoCodeGivenToMember $event): void
    {
        $promoCode = $event->promoCode;

        $this->atTheGym($promoCode->organization_id, fn () => $promoCode->member()->firstOrFail()->notify(
            $promoCode->isAReferralReward() ? ReferralRewarded::for($promoCode) : PromoCodeGiven::for($promoCode),
        ));
    }

    public function handleMembershipFrozen(MembershipWasFrozen $event): void
    {
        $freeze = $event->freeze;

        // A member who froze it in the app knows already (ADR 0026).
        if ($freeze->isFromTheApp()) {
            return;
        }

        $this->atTheGym($freeze->organization_id, fn () => $freeze->membership->member->notify(MembershipFrozen::for($freeze)));
    }

    /**
     * A member turned away at the door. Not for a scan the staff app made
     * offline and sent later: the member was told at the door, maybe hours
     * ago (ADR 0038).
     */
    public function handleCheckInDenied(CheckInDenied $event): void
    {
        $checkIn = $event->checkIn;

        if ($checkIn->offline) {
            return;
        }

        $this->atTheGym($checkIn->organization_id, fn () => $checkIn->member?->notify(VisitDenied::for($checkIn)));
    }

    /**
     * The check-in that leaves a visit pack with one visit left: the first
     * check-in of the day that brings it there, so the member hears once.
     */
    public function handleCheckInAllowed(CheckInAllowed $event): void
    {
        $checkIn = $event->checkIn;

        $this->atTheGym($checkIn->organization_id, function () use ($checkIn): void {
            $membership = $checkIn->membership;

            if ($membership?->visit_limit === null || $checkIn->member === null) {
                return;
            }

            $timezone = $membership->organization->timezone;
            $visitsLeft = $membership->visit_limit - $this->visits->usedOn($timezone, $membership)[$membership->id];

            if ($visitsLeft === 1 && $this->checkIns->isFirstOfItsDay($checkIn, $timezone) && ! self::toldVisitsRunningLow($checkIn->member, $membership)) {
                $checkIn->member->notify(VisitsRunningLow::for($membership));
            }
        });
    }

    /**
     * A class marked came or no-show that leaves the visit pack it was
     * booked through with one visit left (ADR 0063), unless the member heard
     * already.
     */
    public function handleClassPlaceMarked(ClassPlaceMarked $event): void
    {
        $booking = $event->booking;

        if ($booking->class_pass_id !== null) {
            return;
        }

        $this->atTheGym($booking->organization_id, function () use ($booking): void {
            $member = $booking->member;
            $membership = $member === null ? null : $booking->groupClass?->membershipIncludingItFor($member);

            if ($member === null || $membership?->visit_limit === null) {
                return;
            }

            $visitsLeft = $membership->visit_limit - $this->visits->usedOn($membership->organization->timezone, $membership)[$membership->id];

            if ($visitsLeft === 1 && ! self::toldVisitsRunningLow($member, $membership)) {
                $member->notify(VisitsRunningLow::for($membership));
            }
        });
    }

    /**
     * Whether the member was told the pack is running low already, so a
     * check-in and a class the same day don't both tell them.
     */
    private static function toldVisitsRunningLow(Member $member, Membership $membership): bool
    {
        return $member->notifications()
            ->where('type', 'visits_running_low')
            ->where('data->data->membership_id', (string) $membership->id)
            ->exists();
    }

    /**
     * The desk asked for the open link to be texted to the member (ADR 0031).
     */
    public function handlePaymentLinkSentToMember(PaymentLinkSentToMember $event): void
    {
        $paymentLink = $event->paymentLink;

        $this->atTheGym($paymentLink->organization_id, fn () => $paymentLink->member->notify(PaymentLinkSent::for($paymentLink)));
    }

    /**
     * Members of a branch closed, or open other hours, within the next 14
     * days, hear of it when it is added (ADR 0037).
     */
    public function handleBranchClosureScheduled(BranchClosureScheduled $event): void
    {
        $this->atTheGym($event->organizationId, function () use ($event): void {
            $soon = Organization::query()->findOrFail($event->organizationId)->today()->addDays(self::TELL_CLOSURES_DAYS_AHEAD);

            $closures = BranchClosure::query()
                ->with(['branch', 'organization'])
                ->whereKey($event->closureIds)
                ->whereDate('starts_on', '<=', $soon->toDateString())
                ->get();

            foreach ($closures as $closure) {
                BranchClosureMessages::tellMembersOf($closure);
            }
        });
    }

    /**
     * A measurement reached the member's goal (ADR 0074).
     */
    public function handleProgressGoalReached(ProgressGoalReached $event): void
    {
        $goal = $event->goal;

        $this->atTheGym($goal->organization_id, fn () => $goal->member()->firstOrFail()->notify(ProgressGoalReachedForYou::for($goal)));
    }

    /**
     * Members told of a closure hear the branch is open as usual when it is
     * taken back before it ends (ADR 0039).
     */
    public function handleBranchClosureTakenBack(BranchClosureTakenBack $event): void
    {
        if (! $event->membersKnew) {
            return;
        }

        $this->atTheGym($event->organizationId, function () use ($event): void {
            $branch = Branch::query()->with('organization')->find($event->branchId);

            if ($branch !== null) {
                BranchClosureMessages::tellMembersOfReopening($branch, $event->startsOn, $event->endsOn);
            }
        });
    }

    public function handleTrainingSessionBooked(TrainingSessionBooked $event): void
    {
        $session = $event->session;

        $this->atTheGym($session->organization_id, fn () => $session->member()->firstOrFail()->notify(TrainingSessionBookedForYou::for($session)));
    }

    public function handleTrainingSessionDeclined(TrainingSessionDeclined $event): void
    {
        $session = $event->session;

        $this->atTheGym($session->organization_id, fn () => $session->member()->firstOrFail()->notify(TrainingSessionDeclinedForYou::for($session)));
    }

    /**
     * The gym cancelled the member's session; one the member cancelled
     * themselves needs no message to them.
     */
    public function handleTrainingSessionCancelled(TrainingSessionCancelled $event): void
    {
        $session = $event->session;

        if ($event->byTheMember) {
            return;
        }

        $this->atTheGym($session->organization_id, fn () => $session->member()->firstOrFail()->notify(TrainingSessionCancelledByTheGym::for($session)));
    }

    /**
     * A place in a full class went to the member waiting first (ADR 0055).
     */
    public function handleClassPlaceGiven(ClassPlaceGiven $event): void
    {
        $booking = $event->booking;

        $this->atTheGym($booking->organization_id, fn () => $booking->member()->firstOrFail()->notify(ClassPlaceForYou::for($booking->groupClass()->firstOrFail())));
    }

    /**
     * The gym cancelled a class: its booked and waiting members are told.
     */
    public function handleGroupClassCancelled(GroupClassCancelled $event): void
    {
        $groupClass = $event->groupClass;

        $this->atTheGym($groupClass->organization_id, function () use ($groupClass): void {
            foreach ($groupClass->bookings()->whereIn('status', [ClassBookingStatus::Booked->value, ClassBookingStatus::Waiting->value])->with('member')->get() as $booking) {
                $booking->member?->notify(ClassCancelledByTheGym::for($groupClass));
            }
        });
    }

    /**
     * The gym moved a class or changed its trainer: its booked members are told.
     */
    public function handleGroupClassChanged(GroupClassChanged $event): void
    {
        $groupClass = $event->groupClass;

        $this->atTheGym($groupClass->organization_id, function () use ($groupClass): void {
            foreach ($groupClass->bookings()->where('status', ClassBookingStatus::Booked)->with('member')->get() as $booking) {
                $booking->member?->notify(ClassChanged::for($groupClass));
            }
        });
    }

    /**
     * @param  Closure(): void  $tell
     */
    private function atTheGym(int $organizationId, Closure $tell): void
    {
        $this->currentOrganization->run(Organization::query()->findOrFail($organizationId), $tell);
    }
}

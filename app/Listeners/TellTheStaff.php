<?php

namespace App\Listeners;

use App\Domains\Announcements\Events\RepeatingAnnouncementStopped;
use App\Domains\Attendance\Events\CheckInDenied;
use App\Domains\Billing\Enums\PaymentType;
use App\Domains\Billing\Events\CashHandedOver;
use App\Domains\Billing\Events\PaymentLinkNeedsRefund;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Classes\Events\GroupClassesNeedATrainer;
use App\Domains\Memberships\Events\LeadSignedUp;
use App\Domains\Memberships\Events\MembershipFreezeEnded;
use App\Domains\Memberships\Events\MembershipFrozen;
use App\Domains\Memberships\Events\RepeatingOfferStopped;
use App\Domains\Memberships\Events\ScheduledOfferGiven;
use App\Domains\Memberships\Events\ScheduledOfferNotGiven;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Enums\PayAccountNews;
use App\Domains\Payroll\Events\AdvanceGiven;
use App\Domains\Payroll\Events\PayAccountChanged;
use App\Domains\Payroll\Events\PaySentForApproval;
use App\Domains\Payroll\Events\StaffPaid;
use App\Domains\Payroll\Events\StaffPaymentUndone;
use App\Domains\Shifts\Enums\SwapStatus;
use App\Domains\Shifts\Events\DaysChanged;
use App\Domains\Shifts\Events\LeaveAnswered;
use App\Domains\Shifts\Events\LeaveAsked;
use App\Domains\Shifts\Events\SwapMoved;
use App\Domains\Shifts\Events\WeekSet;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Domains\Training\Events\TrainingBoughtInApp;
use App\Domains\Training\Events\TrainingSessionAsked;
use App\Domains\Training\Events\TrainingSessionCancelled;
use App\Notifications\AdvanceGivenToYou;
use App\Notifications\CashHandedToYou;
use App\Notifications\ClassesNeedATrainer;
use App\Notifications\DaysChangedForYou;
use App\Notifications\MemberAskedForSession;
use App\Notifications\MemberCancelledSession;
use App\Notifications\MemberEndedFreeze;
use App\Notifications\MemberFroze;
use App\Notifications\NewLead;
use App\Notifications\NewTrainingClient;
use App\Notifications\OfferGivenToMembers;
use App\Notifications\OfferNotGiven;
use App\Notifications\OnlinePaymentReceived;
use App\Notifications\PayAccountToConfirm;
use App\Notifications\PayWaitsForYou;
use App\Notifications\RefundNeeded;
use App\Notifications\RepeatStopped;
use App\Notifications\ShiftSwapNews;
use App\Notifications\StaffRecipients;
use App\Notifications\TimeOffAnswered;
use App\Notifications\TimeOffAsked;
use App\Notifications\TurnedAwayAtTheDoor;
use App\Notifications\WeekChangedForYou;
use App\Notifications\YourPayAccountChanged;
use App\Notifications\YourPaymentWasUndone;
use App\Notifications\YouWerePaid;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * Tells a gym's staff what needs them (ADR 0027): money paid online, money
 * Chapa took that must be refunded, and freezes members made or ended in the
 * app. The domains only announce events; this is
 * where they become messages to staff, by role and branch (StaffRecipients).
 * Each runs at the event's gym, as a payment confirmed by Chapa comes with no
 * request's gym. Laravel finds the handle methods by the event each takes.
 */
final class TellTheStaff
{
    /** The shortest time between two alerts about the same member turned away. */
    public const TURNED_AWAY_ALERT_EVERY_SECONDS = 3600;

    public function __construct(private CurrentOrganization $currentOrganization) {}

    /**
     * A payment made online, through Chapa; payments taken at the desk were
     * taken by staff, who know.
     */
    public function handlePaymentRecorded(PaymentRecorded $event): void
    {
        $payment = $event->payment;

        if ($payment->type !== PaymentType::Payment || ! $payment->method->isOnline()) {
            return;
        }

        $this->atTheGym($payment->organization_id, fn () => Notification::send(
            StaffRecipients::forMoneyAt($payment->branch),
            OnlinePaymentReceived::for($payment),
        ));
    }

    public function handlePaymentLinkNeedsRefund(PaymentLinkNeedsRefund $event): void
    {
        $paymentLink = $event->paymentLink;

        $this->atTheGym($paymentLink->organization_id, fn () => Notification::send(
            StaffRecipients::forMoneyAt($paymentLink->branch),
            RefundNeeded::for($paymentLink),
        ));
    }

    /**
     * A member froze their membership in the app; staff freezes were made by
     * staff, who know.
     */
    public function handleMembershipFrozen(MembershipFrozen $event): void
    {
        $freeze = $event->freeze;

        if (! $freeze->isFromTheApp()) {
            return;
        }

        $this->atTheGym($freeze->organization_id, fn () => Notification::send(
            StaffRecipients::forMembersAt($freeze->membership->member->homeBranch),
            MemberFroze::for($freeze),
        ));
    }

    /**
     * A member ended a freeze early in the app.
     */
    public function handleMembershipFreezeEnded(MembershipFreezeEnded $event): void
    {
        $membership = $event->membership;

        if (! $event->endedInTheApp) {
            return;
        }

        $this->atTheGym($membership->organization_id, fn () => Notification::send(
            StaffRecipients::forMembersAt($membership->member->homeBranch),
            MemberEndedFreeze::for($membership),
        ));
    }

    /**
     * A member turned away at the door (ADR 0050): the branch's owners and
     * managers, at most once an hour for the same member. Not for an unknown
     * code, nor a scan the staff app made offline and sent later.
     */
    public function handleCheckInDenied(CheckInDenied $event): void
    {
        $checkIn = $event->checkIn;

        if ($checkIn->offline || $checkIn->member_id === null) {
            return;
        }

        if (! Cache::add("turned-away-alert:{$checkIn->member_id}", true, self::TURNED_AWAY_ALERT_EVERY_SECONDS)) {
            return;
        }

        $this->atTheGym($checkIn->organization_id, fn () => Notification::send(
            StaffRecipients::forTheDoorAt($checkIn->branch),
            TurnedAwayAtTheDoor::for($checkIn),
        ));
    }

    /**
     * A member bought training in the app: their trainer hears of the new client (ADR 0053).
     */
    public function handleTrainingBoughtInApp(TrainingBoughtInApp $event): void
    {
        $pack = $event->pack;

        $this->atTheGym($pack->organization_id, fn () => $pack->trainer()->withoutTrashed()->first()?->notify(NewTrainingClient::for($pack)));
    }

    /**
     * A member asked for a session in the app: their trainer confirms or declines it (ADR 0052).
     */
    public function handleTrainingSessionAsked(TrainingSessionAsked $event): void
    {
        $session = $event->session;

        $this->atTheGym($session->organization_id, fn () => $session->trainer()->withoutTrashed()->first()?->notify(MemberAskedForSession::for($session)));
    }

    /**
     * A member cancelled their session in the app: their trainer is told.
     */
    public function handleTrainingSessionCancelled(TrainingSessionCancelled $event): void
    {
        $session = $event->session;

        if (! $event->byTheMember) {
            return;
        }

        $this->atTheGym($session->organization_id, fn () => $session->trainer()->withoutTrashed()->first()?->notify(MemberCancelledSession::for($session)));
    }

    /**
     * Classes left without their trainer, who is off (ADR 0056): the owners
     * and managers of each class's branch, once for that branch's classes.
     */
    public function handleGroupClassesNeedATrainer(GroupClassesNeedATrainer $event): void
    {
        $first = $event->classes->first();

        if ($first === null) {
            return;
        }

        $this->atTheGym($first->organization_id, function () use ($event): void {
            $trainer = Staff::query()->withTrashed()->findOrFail($event->trainerStaffId);

            foreach ($event->classes->sortBy('starts_at')->groupBy('branch_id') as $classes) {
                $branch = $classes->first()?->branch;

                if ($branch !== null) {
                    Notification::send(StaffRecipients::forTheTimetableAt($branch), ClassesNeedATrainer::for($classes->values()->toBase(), $trainer));
                }
            }
        });
    }

    /**
     * An offer scheduled for later was given (ADR 0064): the staff member who
     * scheduled it, if they still work at the gym.
     */
    public function handleScheduledOfferGiven(ScheduledOfferGiven $event): void
    {
        $offer = $event->scheduledOffer;

        $this->atTheGym($offer->organization_id, fn () => Staff::query()->find($offer->scheduled_by_staff_id)?->notify(OfferGivenToMembers::for($offer)));
    }

    /**
     * An offer for an audience wasn't given, its audience past 500 members
     * (ADR 0065): the staff member who scheduled it, to narrow it.
     */
    public function handleScheduledOfferNotGiven(ScheduledOfferNotGiven $event): void
    {
        $offer = $event->scheduledOffer;

        $this->atTheGym($offer->organization_id, fn () => Staff::query()->find($offer->scheduled_by_staff_id)?->notify(OfferNotGiven::for($offer)));
    }

    /**
     * A repeating offer stopped by itself, its audience archived (ADR
     * 0066): the staff member who made it.
     */
    public function handleRepeatingOfferStopped(RepeatingOfferStopped $event): void
    {
        $repeating = $event->repeatingOffer;

        $this->atTheGym($repeating->organization_id, fn () => Staff::query()->find($repeating->created_by_staff_id)?->notify(RepeatStopped::forOffer($repeating)));
    }

    /**
     * A repeating announcement stopped by itself, its audience archived
     * (ADR 0066): the staff member who made it.
     */
    public function handleRepeatingAnnouncementStopped(RepeatingAnnouncementStopped $event): void
    {
        $repeating = $event->repeatingAnnouncement;

        $this->atTheGym($repeating->organization_id, fn () => Staff::query()->find($repeating->created_by_staff_id)?->notify(RepeatStopped::forAnnouncement($repeating)));
    }

    /**
     * Cash handed to a staff member (ADR 0070): they are asked to confirm it.
     */
    public function handleCashHandedOver(CashHandedOver $event): void
    {
        $handover = $event->handover;

        $this->atTheGym($handover->organization_id, fn () => Staff::query()->find($handover->to_staff_id)?->notify(CashHandedToYou::for($handover)));
    }

    /**
     * Someone signed up on the gym's public page (ADR 0075): the desk at the
     * branch they want follows them up.
     */
    public function handleLeadSignedUp(LeadSignedUp $event): void
    {
        $lead = $event->lead;

        $this->atTheGym($lead->organization_id, fn () => Notification::send(StaffRecipients::forLeadsAt($lead->branch), NewLead::for($lead)));
    }

    /**
     * Someone's usual week was changed by someone else (ADR 0079).
     */
    public function handleWeekSet(WeekSet $event): void
    {
        if ($event->staff->is($event->by)) {
            return;
        }

        $this->atTheGym($event->staff->organization_id, fn () => $event->staff->notify(WeekChangedForYou::for($event->staff, $event->by, CarbonImmutable::now())));
    }

    /**
     * Someone's shifts on a day or several were changed by someone else (ADR
     * 0079), by hand or with time off.
     */
    public function handleDaysChanged(DaysChanged $event): void
    {
        if ($event->staff->is($event->by)) {
            return;
        }

        $this->atTheGym($event->staff->organization_id, fn () => $event->staff->notify(DaysChangedForYou::for($event->staff, $event->firstDay, $event->lastDay, $event->by)));
    }

    /**
     * Someone asks for time off (ADR 0085): the owners and managers who can
     * answer.
     */
    public function handleLeaveAsked(LeaveAsked $event): void
    {
        $request = $event->request;

        $this->atTheGym($request->organization_id, fn () => Notification::send(StaffRecipients::forRequestsOf($request->staff()->firstOrFail()), TimeOffAsked::for($request)));
    }

    /**
     * Time off someone asked for was approved or refused (ADR 0085): them.
     */
    public function handleLeaveAnswered(LeaveAnswered $event): void
    {
        $request = $event->request;

        $this->atTheGym($request->organization_id, fn () => Staff::query()->find($request->staff_id)?->notify(TimeOffAnswered::for($request)));
    }

    /**
     * A swap of shifts moved on (ADR 0085): whoever it waits for next, or
     * whom the answer concerns.
     */
    public function handleSwapMoved(SwapMoved $event): void
    {
        $swap = $event->swap;

        $this->atTheGym($swap->organization_id, function () use ($event, $swap): void {
            [$asker, $colleague] = [Staff::query()->find($swap->staff_id), Staff::query()->find($swap->colleague_staff_id)];
            $exchanges = $swap->isExchange();

            // The text for each, and who gets it.
            $news = match ($event->status) {
                SwapStatus::Asked => $swap->is_for_everyone ? [['staff_shift_offered', self::whoCouldTake($swap)]] : [[$exchanges ? 'staff_exchange_asked' : 'staff_swap_asked', [$colleague]]],
                SwapStatus::Accepted => [['staff_swap_accepted', [$asker]], ['staff_swap_to_approve', StaffRecipients::forSwap($swap)->all()]],
                SwapStatus::Declined => [['staff_swap_declined', [$asker]]],
                SwapStatus::Approved => [[$exchanges ? 'staff_exchange_approved' : 'staff_swap_approved', [$asker, $colleague]]],
                SwapStatus::Refused => [['staff_swap_refused', [$asker, $colleague]]],
                // Someone only asked had nothing to count on yet.
                SwapStatus::Withdrawn => $event->before === SwapStatus::Accepted ? [['staff_swap_withdrawn', [$colleague]]] : [],
                SwapStatus::Lapsed => [],
            };

            foreach ($news as [$type, $staff]) {
                Notification::send(array_filter($staff), ShiftSwapNews::for($swap, $type));
            }
        });
    }

    /**
     * @return list<Staff>
     */
    private static function whoCouldTake(ShiftSwap $swap): array
    {
        $shift = $swap->shift()->first();

        return $shift === null ? [] : array_values(ShiftSwap::whoCouldTake($shift, CarbonImmutable::now())->all());
    }

    /**
     * Someone's month of pay was sent for approval (ADR 0080): the owners
     * hear of the first of the month that waits, not of each person.
     */
    public function handlePaySentForApproval(PaySentForApproval $event): void
    {
        if ($event->othersWaiting) {
            return;
        }

        $this->atTheGym($event->pay->organization_id, fn () => Notification::send(
            StaffRecipients::forPayToApprove()->reject(fn (Staff $owner): bool => $owner->is($event->by)),
            PayWaitsForYou::for($event->pay, $event->by),
        ));
    }

    /**
     * Someone's month of pay was marked paid by someone else (ADR 0080).
     * Someone archived can't open the panel, and isn't told.
     */
    public function handleStaffPaid(StaffPaid $event): void
    {
        if ($event->pay->staff_id === $event->by->id) {
            return;
        }

        $this->atTheGym($event->pay->organization_id, fn () => Staff::query()->find($event->pay->staff_id)?->notify(YouWerePaid::for($event->pay)));
    }

    /**
     * Someone else undid a month of pay marked paid by mistake (ADR 0080), so
     * who was told they were paid hears that they weren't yet.
     */
    public function handleStaffPaymentUndone(StaffPaymentUndone $event): void
    {
        if ($event->pay->staff_id === $event->by->id) {
            return;
        }

        $this->atTheGym($event->pay->organization_id, fn () => Staff::query()->find($event->pay->staff_id)?->notify(YourPaymentWasUndone::for($event->pay)));
    }

    /**
     * Someone was given an advance on their salary by someone else (ADR 0080).
     */
    public function handleAdvanceGiven(AdvanceGiven $event): void
    {
        if ($event->advance->staff_id === $event->by->id) {
            return;
        }

        $this->atTheGym($event->advance->organization_id, fn () => Staff::query()->find($event->advance->staff_id)?->notify(AdvanceGivenToYou::for($event->advance)));
    }

    /**
     * Someone's bank account waits for the owners, or someone else changed it
     * (ADR 0086). The owners hear once until it is answered.
     */
    public function handlePayAccountChanged(PayAccountChanged $event): void
    {
        $this->atTheGym($event->person->organization_id, function () use ($event): void {
            if ($event->news === PayAccountNews::Entered && ! $event->ownersKnow) {
                Notification::send(StaffRecipients::forPayToApprove(), PayAccountToConfirm::for($event->person, $event->lastFour));
            }

            if (! $event->person->is($event->by)) {
                Staff::query()->find($event->person->id)?->notify(YourPayAccountChanged::for($event->news, $event->lastFour, $event->by));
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

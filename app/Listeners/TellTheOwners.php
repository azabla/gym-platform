<?php

namespace App\Listeners;

use App\Domains\Organizations\Events\GymClosed as GymWasClosed;
use App\Domains\Organizations\Events\SupportVisitStarted as SupportVisitWasStarted;
use App\Domains\Organizations\Models\Organization;
use App\Domains\PlatformBilling\Enums\GymBillReminder;
use App\Domains\PlatformBilling\Events\GymBillReminderDue;
use App\Domains\PlatformBilling\Events\GymExtraEnding;
use App\Domains\PlatformBilling\Events\GymExtraGiven;
use App\Domains\PlatformBilling\Events\GymInvoiceIssued;
use App\Domains\PlatformBilling\Events\GymInvoicePaid;
use App\Domains\PlatformBilling\Events\GymPausedForUnpaidBill;
use App\Domains\PlatformBilling\Events\GymPlanChanged;
use App\Domains\PlatformBilling\Events\GymTrialEnding;
use App\Domains\PlatformBilling\Events\PlanRequestDeclined;
use App\Notifications\GymBillDueToday;
use App\Notifications\GymBillIssued;
use App\Notifications\GymBillOverdue;
use App\Notifications\GymBillPaid;
use App\Notifications\GymClosed;
use App\Notifications\GymPausedForUnpaidBill as GymPausedMessage;
use App\Notifications\GymPausesTomorrow;
use App\Notifications\GymTrialEndsSoon;
use App\Notifications\PlatformExtraEnds;
use App\Notifications\PlatformExtraGiven;
use App\Notifications\PlatformPlanChanged;
use App\Notifications\PlatformPlanDeclined;
use App\Notifications\SupportVisitStarted;

/**
 * Tells a gym's owners about the platform's bill (ADR 0045): an invoice
 * issued, its reminders, the gym paused for it, and it paid; about their
 * platform plan (ADR 0081): changed, declined or its trial ending; about
 * extras on top of it (ADR 0083); and about the
 * platform's support opening their panel and closing the gym (ADR 0048). The domain only
 * announces events; this is where they become messages. Laravel finds the
 * handle methods by the event each takes.
 */
final class TellTheOwners
{
    public function handleGymInvoiceIssued(GymInvoiceIssued $event): void
    {
        GymBillIssued::for($event->invoice)->toOwnersOf($event->invoice);
    }

    public function handleGymBillReminderDue(GymBillReminderDue $event): void
    {
        $message = match ($event->reminder) {
            GymBillReminder::DueToday => GymBillDueToday::for($event->invoice),
            GymBillReminder::Overdue => GymBillOverdue::for($event->invoice),
            GymBillReminder::PausesTomorrow => GymPausesTomorrow::for($event->invoice),
        };

        $message->toOwnersOf($event->invoice);
    }

    public function handleGymPausedForUnpaidBill(GymPausedForUnpaidBill $event): void
    {
        GymPausedMessage::for($event->invoice)->toOwnersOf($event->invoice);
    }

    public function handleGymInvoicePaid(GymInvoicePaid $event): void
    {
        GymBillPaid::for($event->invoice, $event->reopenedTheGym)->toOwnersOf($event->invoice);
    }

    /**
     * The gym is on another platform plan (ADR 0081).
     */
    public function handleGymPlanChanged(GymPlanChanged $event): void
    {
        PlatformPlanChanged::for($event->subscription, $event->move)->toOwnersAt(self::gym($event->subscription->organization_id));
    }

    public function handlePlanRequestDeclined(PlanRequestDeclined $event): void
    {
        PlatformPlanDeclined::for($event->request)->toOwnersAt(self::gym($event->request->organization_id));
    }

    public function handleGymTrialEnding(GymTrialEnding $event): void
    {
        GymTrialEndsSoon::for($event->subscription, $event->lacks, $event->over)->toOwnersAt(self::gym($event->subscription->organization_id));
    }

    /**
     * Something on top of its plan, given or about to end (ADR 0083).
     */
    public function handleGymExtraGiven(GymExtraGiven $event): void
    {
        PlatformExtraGiven::for($event->extra)->toOwnersAt(self::gym($event->extra->organization_id));
    }

    public function handleGymExtraEnding(GymExtraEnding $event): void
    {
        $gym = self::gym($event->extra->organization_id);

        PlatformExtraEnds::for($event->extra, $gym)->toOwnersAt($gym);
    }

    /**
     * The platform closed the gym for good (ADR 0048).
     */
    public function handleGymClosed(GymWasClosed $event): void
    {
        GymClosed::for($event->gym)->toOwnersOf($event->gym);
    }

    /**
     * A platform admin opened the gym's panel to help (ADR 0048).
     */
    public function handleSupportVisitStarted(SupportVisitWasStarted $event): void
    {
        $visit = $event->visit;

        SupportVisitStarted::for($visit, Organization::query()->findOrFail($visit->organization_id))->toOwnersOf($visit);
    }

    private static function gym(int $id): Organization
    {
        return Organization::query()->findOrFail($id);
    }
}

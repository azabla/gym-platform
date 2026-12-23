<?php

namespace App\Notifications;

use App\Domains\Memberships\Models\Lead;
use App\Domains\Notifications\Enums\StaffNotificationTopic;
use App\Domains\Organizations\Models\Organization;

/**
 * Someone signed up on the gym's public page (ADR 0075): at which branch, or
 * the gym when they named none. It opens the lead. It doesn't name them, so
 * no inbox keeps the name of a lead that is erased.
 */
final class NewLead extends StaffNotification
{
    public static function for(Lead $lead): self
    {
        return new self(
            details: [
                'place' => $lead->branch !== null ? $lead->branch->name : Organization::query()->findOrFail($lead->organization_id)->name,
            ],
            data: [
                'lead_id' => (string) $lead->id,
            ],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_new_lead';
    }

    public function topic(): StaffNotificationTopic
    {
        return StaffNotificationTopic::Leads;
    }
}

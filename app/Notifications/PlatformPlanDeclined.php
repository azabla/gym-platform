<?php

namespace App\Notifications;

use App\Domains\PlatformBilling\Models\PlanRequest;

/**
 * The platform declined an owner's request for another plan, and why (ADR 0081).
 */
final class PlatformPlanDeclined extends GymBillNotification
{
    public static function for(PlanRequest $request): self
    {
        return new self(
            details: ['plan' => $request->plan->name, 'reason' => (string) $request->decline_reason],
            data: ['platform_plan_id' => (string) $request->platform_plan_id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_plan_declined';
    }
}

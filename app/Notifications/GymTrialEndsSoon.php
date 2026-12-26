<?php

namespace App\Notifications;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\Models\GymSubscription;

/**
 * The gym's free trial ends in a few days, and its plan lacks some of what
 * the trial has (ADR 0081), so owners can ask for a bigger plan in time.
 */
final class GymTrialEndsSoon extends GymBillNotification
{
    /**
     * @param  list<Feature>  $lacks
     * @param  array<string, array{now: int, most: int}>  $over  by Limit value
     */
    public static function for(GymSubscription $subscription, array $lacks, array $over): self
    {
        $changes = $lacks === [] ? [] : [['translate' => 'staff_notifications.plan_parts.lacks', 'with' => ['features' => PlatformPlanChanged::named($lacks)]]];

        foreach ($over as $limit => $numbers) {
            $changes[] = ['translate' => 'staff_notifications.plan_parts.over', 'with' => ['what' => ['translate' => Limit::from($limit)->label()], ...$numbers]];
        }

        return new self(
            details: [
                'plan' => $subscription->plan->name,
                'ends_on' => $subscription->trial_ends_on?->toDateString() ?? '',
                'changes' => ['each' => $changes, 'between' => ' '],
            ],
            data: ['platform_plan_id' => (string) $subscription->platform_plan_id],
        );
    }

    public function databaseType(object $notifiable): string
    {
        return 'staff_trial_ending';
    }
}

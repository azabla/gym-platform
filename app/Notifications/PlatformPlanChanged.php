<?php

namespace App\Notifications;

use App\Domains\Organizations\Packages\Feature;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\PlanMove;

/**
 * The gym is on another platform plan: what is new now, and what ends and
 * when (ADR 0081). It also answers the owner who asked for the plan.
 */
final class PlatformPlanChanged extends GymBillNotification
{
    public static function for(GymSubscription $subscription, PlanMove $move): self
    {
        $changes = [];

        if ($move->opens !== []) {
            $changes[] = ['translate' => 'staff_notifications.plan_parts.opens', 'with' => ['features' => self::named($move->opens)]];
        }

        foreach ($move->endings() as $ending) {
            $features = self::named($ending['features']);
            $changes[] = $ending['last_day'] === null
                ? ['translate' => 'staff_notifications.plan_parts.ends_at_once', 'with' => ['features' => $features]]
                : ['translate' => 'staff_notifications.plan_parts.ends', 'with' => ['features' => $features, 'ends_on' => $ending['last_day']->toDateString()]];
        }

        return new self(
            details: ['plan' => $subscription->plan->name, 'changes' => ['each' => $changes, 'between' => ' ']],
            data: ['platform_plan_id' => (string) $subscription->platform_plan_id],
        );
    }

    /**
     * The features' names, written in the reader's language.
     *
     * @param  list<Feature>  $features
     * @return array{each: list<array{translate: string}>, between: string}
     */
    public static function named(array $features): array
    {
        return ['each' => array_map(fn (Feature $feature): array => ['translate' => $feature->label()], $features), 'between' => ', '];
    }

    public function databaseType(object $notifiable): string
    {
        $changes = $this->details['changes'] ?? null;

        return is_array($changes) && ($changes['each'] ?? []) !== [] ? 'staff_plan_changed' : 'staff_plan_changed_same_features';
    }
}

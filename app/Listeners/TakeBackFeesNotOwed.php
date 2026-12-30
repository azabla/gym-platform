<?php

namespace App\Listeners;

use App\Domains\Billing\Fees\MissedFees;
use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Events\ClassPlaceMarked;
use App\Domains\Classes\Events\GroupClassCancelled;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;

/**
 * A fee the member doesn't owe after all is taken back (ADR 0087): their
 * no-show is put right, or the gym cancels the class they paid to cancel
 * late. Classes only announces it; Billing cancels the invoice.
 */
final class TakeBackFeesNotOwed
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function handleClassPlaceMarked(ClassPlaceMarked $event): void
    {
        if ($event->booking->status !== ClassBookingStatus::Attended) {
            return;
        }

        $gym = Organization::query()->findOrFail($event->booking->organization_id);

        $this->currentOrganization->run($gym, function () use ($event, $gym): void {
            MissedFees::takeBack($event->booking, __('The member came to the class.', [], $gym->messageLanguage()->value));
        });
    }

    public function handleGroupClassCancelled(GroupClassCancelled $event): void
    {
        $gym = Organization::query()->findOrFail($event->groupClass->organization_id);

        $this->currentOrganization->run($gym, function () use ($event, $gym): void {
            MissedFees::takeBackAllOf($event->groupClass, __('The gym cancelled the class.', [], $gym->messageLanguage()->value));
        });
    }
}

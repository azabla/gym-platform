<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Memberships\Models\Lead;
use App\Domains\Organizations\Models\Organization;

/**
 * The leads added in the period (ADR 0075), at the branches or with none,
 * oldest first: who they are, where they came from, where they stand, and
 * how many days they took to join.
 */
final class LeadsReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'leads';
    }

    public function headings(): array
    {
        return [
            'Name', 'Phone', 'Email', 'Source', 'Interest', 'Branch', 'Status', 'Added on', 'Added by',
            'Assigned to', 'Follow up on', 'Trial started on', 'Joined on', 'Days to join', 'Lost on', 'Lost reason', 'Sent by',
        ];
    }

    public function rows(): iterable
    {
        $leads = Lead::query()
            ->atAnyOf($this->period->branchIds)
            ->where('created_at', '>=', $this->period->startsAt())
            ->where('created_at', '<', $this->period->endsBefore())
            ->with(['branch', 'addedBy.user', 'assignedTo.user', 'referredBy'])
            ->orderBy('id');

        foreach ($leads->lazy(self::CHUNK) as $lead) {
            $addedOn = $this->day($lead->created_at?->setTimezone($this->gym()->timezone));
            $joinedOn = $this->day($lead->joined_at?->setTimezone($this->gym()->timezone));

            yield [
                $lead->full_name,
                $lead->phone,
                (string) $lead->email,
                $lead->source->label(),
                (string) $lead->interest,
                (string) $lead->branch?->name,
                $lead->status->label(),
                $addedOn,
                (string) $lead->addedBy?->user?->name,
                (string) $lead->assignedTo?->user?->name,
                $this->day($lead->next_follow_up_on),
                $this->day($lead->trial_started_at?->setTimezone($this->gym()->timezone)),
                $joinedOn,
                $joinedOn === '' ? '' : (string) (int) date_create_immutable($addedOn)->diff(date_create_immutable($joinedOn))->days,
                $this->day($lead->lost_at?->setTimezone($this->gym()->timezone)),
                (string) $lead->lost_reason,
                (string) $lead->referredBy?->full_name,
            ];
        }
    }

    protected function gym(): Organization
    {
        return $this->period->gym;
    }

    protected function describeDays(): string
    {
        return $this->period->describe();
    }
}

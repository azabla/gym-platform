<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Database\Eloquent\Builder;

/**
 * The money log for the period (ADR 0046, 0069): who did what with the
 * gym's money, oldest first, at the branches and the gym-wide records,
 * optionally only one staff member's, some actions, or the flagged ones.
 * Each line is written as the panel writes it.
 */
final class MoneyLogReport extends Report
{
    /**
     * @param  list<ActivityAction>  $actions  none for every action
     */
    public function __construct(
        private readonly ReportPeriod $period,
        private readonly Staff $reader,
        private readonly ?int $staffId = null,
        private readonly array $actions = [],
        private readonly ?bool $flagged = null,
    ) {}

    public function name(): string
    {
        return 'money-log';
    }

    public function headings(): array
    {
        return ['Done', 'Branch', 'Who', 'What', 'Line', 'Flagged', 'About', 'About id'];
    }

    public function rows(): iterable
    {
        foreach ($this->records()->lazy(self::CHUNK) as $record) {
            yield [
                $this->moment($record->occurred_at),
                $record->branch === null ? 'Whole gym' : (string) $record->branch->name,
                $record->staff === null ? 'Online, or the platform' : (string) $record->staff->user?->name,
                $record->action->label(),
                MoneyLogText::of($record),
                $record->flagged ? 'Yes' : 'No',
                (string) $record->subject_type,
                (string) $record->subject_id,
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

    /**
     * @return Builder<ActivityRecord>
     */
    private function records(): Builder
    {
        return self::filtered(ActivityRecord::query(), $this->staffId, $this->actions, $this->flagged)
            ->seenAtBranches($this->period->branchIds)
            ->seenBy($this->reader)
            ->where('occurred_at', '>=', $this->period->startsAt())
            ->where('occurred_at', '<', $this->period->endsBefore())
            ->with(['staff.user', 'branch'])
            ->orderBy('occurred_at')
            ->orderBy('id');
    }

    /**
     * The records of one staff member, some actions, flagged or not, as the
     * report and the staff API filter them.
     *
     * @param  Builder<ActivityRecord>  $query
     * @param  list<ActivityAction>  $actions
     * @return Builder<ActivityRecord>
     */
    public static function filtered(Builder $query, ?int $staffId, array $actions, ?bool $flagged): Builder
    {
        return $query
            ->when($staffId !== null, fn (Builder $query) => $query->where('staff_id', $staffId))
            ->when($actions !== [], fn (Builder $query) => $query->whereIn('action', array_map(fn (ActivityAction $action): string => $action->value, $actions)))
            ->when($flagged !== null, fn (Builder $query) => $query->where('flagged', $flagged));
    }
}

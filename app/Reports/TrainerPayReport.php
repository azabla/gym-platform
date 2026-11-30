<?php

declare(strict_types=1);

namespace App\Reports;

use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainerRateKind;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainingSession;

/**
 * What each trainer earned for the sessions of the period (ADR 0052): their
 * rate now, sessions completed and missed, and the money fixed on each
 * session when it was marked. Trainers who gave none are listed with zeros.
 */
final class TrainerPayReport extends Report
{
    public function __construct(private readonly ReportPeriod $period) {}

    public function name(): string
    {
        return 'trainer-pay';
    }

    public function headings(): array
    {
        return ['Trainer', 'Pay a session', 'Completed', 'No-shows', 'Earned', 'Currency'];
    }

    public function rows(): iterable
    {
        $earnings = TrainingSession::earningsBetween($this->period->startsAt(), $this->period->endsBefore(), $this->period->branchIds);
        $rates = TrainerRate::query()->get()->keyBy('trainer_staff_id');
        $trainers = Staff::query()->withTrashed()->with('user')
            ->where(fn ($query) => $query->where('role', StaffRole::Trainer)->whereNull('deleted_at')->orWhereIn('id', array_keys($earnings)))
            ->get()
            ->sortBy(fn (Staff $staff): string => (string) $staff->user?->name);

        foreach ($trainers as $trainer) {
            $earned = $earnings[$trainer->id] ?? ['completed' => 0, 'no_shows' => 0, 'earned' => Money::zero()];
            $rate = $rates->get($trainer->id);

            yield [
                (string) $trainer->user?->name,
                match (true) {
                    $rate === null => 'Not set',
                    $rate->kind === TrainerRateKind::Percent => "{$rate->percent}% of the price",
                    default => $rate->amount()->toDecimal(),
                },
                (string) $earned['completed'],
                (string) $earned['no_shows'],
                $earned['earned']->toDecimal(),
                $earned['earned']->currency->value,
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

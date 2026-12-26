<?php

declare(strict_types=1);

namespace App\Domains\Training\Pay;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Pay\SessionEarnings;
use App\Domains\Training\Models\TrainingSession;
use Carbon\CarbonImmutable;

/**
 * Tells staff pay (ADR 0080) what each trainer earned for the sessions of a
 * month, as the Trainer pay page adds them up (ADR 0052).
 */
final class EarningsForPay implements SessionEarnings
{
    public function inMonth(Organization $gym, CarbonImmutable $month): array
    {
        $firstDay = CarbonImmutable::parse($month->startOfMonth()->toDateString(), $gym->timezone);

        return array_map(
            fn (array $row): array => ['sessions' => $row['completed'] + $row['no_shows'], 'earned' => $row['earned']],
            TrainingSession::earningsBetween($firstDay->utc(), $firstDay->addMonth()->utc()),
        );
    }
}

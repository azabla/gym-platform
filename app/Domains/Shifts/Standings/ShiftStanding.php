<?php

declare(strict_types=1);

namespace App\Domains\Shifts\Standings;

use App\Domains\Shifts\Enums\ShiftState;
use Carbon\CarbonImmutable;

/**
 * Where one shift stands: when they came and went, and by how many minutes
 * they were late or left early, 0 when the gym lets that many pass.
 */
final readonly class ShiftStanding
{
    public function __construct(
        public ShiftState $state,
        public ?CarbonImmutable $cameAt = null,
        public ?CarbonImmutable $wentAt = null,
        public int $minutesLate = 0,
        public int $minutesEarly = 0,
    ) {}

    /**
     * They came, neither late nor leaving early.
     */
    public function isOnTime(): bool
    {
        return $this->cameAt !== null && $this->minutesLate === 0 && $this->minutesEarly === 0;
    }
}

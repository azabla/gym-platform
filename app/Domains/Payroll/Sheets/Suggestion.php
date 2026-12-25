<?php

declare(strict_types=1);

namespace App\Domains\Payroll\Sheets;

use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Shared\Money\Money;

/**
 * An amount the month's facts suggest (ADR 0080), below zero when it would
 * be taken off, and what a person decided: the amount that counts, zero when
 * they left it out, or null while nobody has. One decided before its facts
 * changed is to be decided again.
 */
final readonly class Suggestion
{
    /**
     * @param  array<string, int|string>  $details
     */
    public function __construct(
        public PayLineKind $kind,
        public Money $amount,
        public array $details,
        public ?Money $decided = null,
        public bool $changedSinceDecided = false,
    ) {}

    public function isUndecided(): bool
    {
        return $this->decided === null;
    }
}

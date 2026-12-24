<?php

declare(strict_types=1);

namespace App\Domains\Billing\Balances;

use App\Domains\Billing\Enums\AgreedPartStatus;
use App\Domains\Billing\Models\AgreedPart;
use App\Domains\Shared\Money\Money;

/**
 * One agreed part and how it stands: what is still owed on it, and whether
 * it is paid, late, due today or still to come (ADR 0077).
 */
final readonly class PartStanding
{
    public function __construct(
        public AgreedPart $part,
        public Money $owed,
        public AgreedPartStatus $status,
    ) {}
}

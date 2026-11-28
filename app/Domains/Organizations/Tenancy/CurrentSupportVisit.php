<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Tenancy;

use App\Domains\Organizations\Models\SupportVisit;
use Illuminate\Container\Attributes\Scoped;

/**
 * The platform admin's support visit the current request is part of, when
 * an admin rather than the gym's own staff is looking at its panel (ADR
 * 0048). Everything is read-only while it is set. Scoped, like
 * CurrentStaff.
 */
#[Scoped]
final class CurrentSupportVisit
{
    private ?SupportVisit $visit = null;

    public function set(SupportVisit $visit): void
    {
        $this->visit = $visit;
    }

    public function get(): ?SupportVisit
    {
        return $this->visit;
    }

    public function has(): bool
    {
        return $this->visit !== null;
    }
}

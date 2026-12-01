<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Pricing;

use App\Domains\Memberships\Enums\SaleKind;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Shared\Money\Money;

/**
 * Something about to be sold that a discount may apply to (ADR 0058): its
 * kind, its id among that kind (a plan, training package or class pass
 * type), its name and its list price. The desk and the app describe training
 * and passes this way, so Memberships prices them without knowing those
 * domains.
 */
final readonly class Sale
{
    public function __construct(
        public SaleKind $kind,
        public int $id,
        public string $name,
        public Money $listPrice,
    ) {}

    public static function ofPlan(Plan $plan): self
    {
        return new self(SaleKind::Plan, (int) $plan->getKey(), $plan->name, $plan->price);
    }
}

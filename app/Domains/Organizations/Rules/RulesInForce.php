<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

use App\Domains\Organizations\Models\GymRules;
use Illuminate\Container\Attributes\Scoped;

/**
 * Each gym's rules (ADR 0082), looked up once a request or job, since a list
 * asks for them on every row. Ask through GymRules::of().
 */
#[Scoped]
final class RulesInForce
{
    /** @var array<int, GymRules> */
    private array $rules = [];

    public function of(int $organizationId): GymRules
    {
        return $this->rules[$organizationId] ??= GymRules::query()->acrossOrganizations()->where('organization_id', $organizationId)->first()
            ?? (new GymRules)->forceFill(['organization_id' => $organizationId]);
    }

    /**
     * Forget what is remembered, once a gym's rules change.
     */
    public function forget(): void
    {
        $this->rules = [];
    }
}

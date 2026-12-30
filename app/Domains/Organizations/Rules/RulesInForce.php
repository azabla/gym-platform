<?php

declare(strict_types=1);

namespace App\Domains\Organizations\Rules;

use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\GymRules;
use Illuminate\Container\Attributes\Scoped;

/**
 * Each gym's rules (ADR 0082), looked up once a request or job, since a list
 * asks for them on every row, and those of its branches that have numbers of
 * their own (ADR 0087). Ask through GymRules::of() and GymRules::at().
 */
#[Scoped]
final class RulesInForce
{
    /** @var array<int, GymRules> */
    private array $rules = [];

    /** @var array<int, array<int, GymRules>> by gym, then branch */
    private array $atBranches = [];

    public function of(int $organizationId): GymRules
    {
        return $this->rules[$organizationId] ??= GymRules::query()->acrossOrganizations()->where('organization_id', $organizationId)->first()
            ?? (new GymRules)->forceFill(['organization_id' => $organizationId]);
    }

    /**
     * What counts at each branch with a number of its own, by branch id. The
     * others have the gym's.
     *
     * @return array<int, GymRules>
     */
    public function atBranches(int $organizationId): array
    {
        return $this->atBranches[$organizationId] ??= BranchRules::query()->acrossOrganizations()->where('organization_id', $organizationId)->get()
            ->mapWithKeys(fn (BranchRules $own): array => [$own->branch_id => $this->of($organizationId)->withThoseOf($own)])
            ->all();
    }

    /**
     * Forget what is remembered, once a gym's or a branch's rules change.
     */
    public function forget(): void
    {
        $this->rules = [];
        $this->atBranches = [];
    }
}

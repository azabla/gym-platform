<?php

namespace App\Http\Requests\Api\V1\Payments\Concerns;

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPack;
use App\Http\Requests\Api\V1\Concerns\AtABranchTheStaffMemberWorksAt;
use Carbon\CarbonImmutable;
use Closure;

/**
 * The amount and branch rules shared by every request that takes money for
 * the membership or training pack in the URL: a payment, a refund and a
 * payment link, so they all say the same things.
 */
trait TakesMoneyForAMembership
{
    use AtABranchTheStaffMemberWorksAt;

    protected function membership(): Membership
    {
        return $this->route('membership');
    }

    /**
     * What the money is for: the membership in the URL, the training pack
     * (ADR 0052) or the class pass (ADR 0057).
     */
    protected function paidFor(): Membership|TrainingPack|ClassPass
    {
        return $this->route('membership') ?? $this->route('training_pack') ?? $this->route('class_pass');
    }

    protected function today(): CarbonImmutable
    {
        return app(CurrentOrganization::class)->get()->today();
    }

    protected function moreThanZero(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (Money::of((string) $value)->isZero()) {
                $fail('The amount must be more than zero.');
            }
        };
    }
}

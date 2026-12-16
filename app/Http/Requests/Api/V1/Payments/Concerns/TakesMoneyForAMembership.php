<?php

namespace App\Http\Requests\Api\V1\Payments\Concerns;

use App\Domains\Billing\Models\Invoice;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Currency;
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
     * (ADR 0052), the class pass (ADR 0057) or the invoice (ADR 0071).
     */
    protected function paidFor(): Membership|TrainingPack|ClassPass|Invoice
    {
        return $this->route('membership') ?? $this->route('training_pack') ?? $this->route('class_pass') ?? $this->route('invoice');
    }

    /**
     * The currency of what the money is for.
     */
    protected function currencyOfPaidFor(): Currency
    {
        $paidFor = $this->paidFor();

        return ($paidFor instanceof Invoice ? $paidFor->total : $paidFor->price)->currency;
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

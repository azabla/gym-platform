<?php

declare(strict_types=1);

namespace App\Domains\Payroll;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Payroll\Exceptions\PayRefused;
use Carbon\CarbonImmutable;

/**
 * When and how money of staff pay left the gym (ADR 0080): by a method the
 * gym pays with, today or before.
 */
final readonly class PaidHow
{
    private function __construct(
        public CarbonImmutable $on,
        public PaymentMethod $method,
        public ?string $reference,
    ) {}

    /**
     * @throws PayRefused
     */
    public static function of(Organization $gym, CarbonImmutable $on, PaymentMethod $method, ?string $reference = null): self
    {
        if ($on->greaterThan($gym->today())) {
            throw PayRefused::paidInTheFuture();
        }

        if (! in_array($method, PaymentMethod::forTheDesk(), true)) {
            throw PayRefused::methodNotForPay();
        }

        return new self($on, $method, $reference === null || trim($reference) === '' ? null : trim($reference));
    }
}

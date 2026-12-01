<?php

declare(strict_types=1);

namespace App\Domains\Memberships\Events;

use App\Domains\Memberships\Models\PromoCode;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Staff gave a member a promo code of their own (ADR 0061).
 */
final class PromoCodeGivenToMember implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly PromoCode $promoCode) {}
}

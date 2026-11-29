<?php

declare(strict_types=1);

namespace App\Domains\Members\Events;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Staff;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An owner asked for a member to be erased (ADR 0049), once the transaction
 * commits: their memberships are cancelled, their QR code stops working and
 * they are told the day their details go.
 */
final class MemberErasureRequested implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly Member $member,
        public readonly Staff $by,
    ) {}
}

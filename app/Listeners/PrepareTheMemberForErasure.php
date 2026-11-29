<?php

namespace App\Listeners;

use App\Domains\Attendance\Enums\CredentialRevocation;
use App\Domains\Attendance\Models\AccessCredential;
use App\Domains\Members\Events\MemberErasureRequested;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Notifications\MemberErasureScheduled;

/**
 * Once an owner asks for a member to be erased (ADR 0049): their running and
 * upcoming memberships are cancelled, their QR code stops working at the
 * door, and they are told by SMS the day their details go, so they can ask
 * at the gym if it is a mistake. Members only announces the request.
 */
final class PrepareTheMemberForErasure
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    public function handle(MemberErasureRequested $event): void
    {
        $member = $event->member;
        $gym = Organization::query()->findOrFail($member->organization_id);

        $this->currentOrganization->run($gym, function () use ($event, $member, $gym): bool {
            $memberships = Membership::query()
                ->where('member_id', $member->getKey())
                ->notCancelled()
                ->where('ends_on', '>=', $gym->today()->toDateString())
                ->get();

            foreach ($memberships as $membership) {
                $membership->cancel($event->by, __('The member asked to be erased.', [], $gym->messageLanguage()->value));
            }

            foreach (AccessCredential::query()->where('member_id', $member->getKey())->active()->get() as $credential) {
                $credential->revoke(CredentialRevocation::SignedOut);
            }

            $member->notify(MemberErasureScheduled::for($member, $gym));

            return true;
        });
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Members\CurrentMember;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Controllers\Controller;
use App\Http\Controllers\JoinController;
use Illuminate\Http\JsonResponse;

class MyReferralsController extends Controller
{
    /**
     * Refer a friend (ADR 0076): the member's code and link to share, what
     * each side gets, and how many friends they sent, who joined and who
     * earned them a code. Friends aren't named. While `on` is false the gym
     * gives nothing for it, so the app doesn't offer it.
     */
    public function show(CurrentMember $currentMember, CurrentOrganization $currentOrganization): JsonResponse
    {
        $member = $currentMember->get();
        $gym = $currentOrganization->get();
        $terms = ReferralTerms::of($gym);

        return response()->json(['data' => [
            'on' => $terms->areOn(),
            'code' => $member->referral_code,
            'link' => JoinController::inviteLinkOf($member, $gym),
            'you_get' => $terms->reward === null ? null : ['discount' => $terms->reward, 'days' => Referrals::REWARD_FOR_DAYS],
            'friend_gets' => $terms->welcome === null ? null : ['discount' => $terms->welcome, 'days' => Referrals::WELCOME_FOR_DAYS],
            'friends' => Referrals::countsFor($member),
        ]]);
    }
}

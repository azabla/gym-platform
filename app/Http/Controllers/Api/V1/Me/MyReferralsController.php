<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Members\CurrentMember;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Memberships\Referrals\Referrals;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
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
     * gives nothing for it, so the app doesn't offer it. `link` is null for
     * a gym without the sign-up page, whose friends say the code at the desk
     * (ADR 0081).
     */
    public function show(CurrentMember $currentMember, CurrentOrganization $currentOrganization, Packages $packages): JsonResponse
    {
        $member = $currentMember->get();
        $gym = $currentOrganization->get();
        $terms = ReferralTerms::of($gym);
        $isOn = $terms->areOn();

        return response()->json(['data' => [
            'on' => $isOn,
            'code' => $member->referral_code,
            'link' => $packages->includes(Feature::Leads) ? JoinController::inviteLinkOf($member, $gym) : null,
            'you_get' => ! $isOn || $terms->reward === null ? null : ['discount' => $terms->reward, 'days' => GymRules::of($gym)->reward_code_days],
            'friend_gets' => ! $isOn || $terms->welcome === null ? null : ['discount' => $terms->welcome, 'days' => GymRules::of($gym)->welcome_code_days],
            'friends' => Referrals::countsFor($member),
        ]]);
    }
}

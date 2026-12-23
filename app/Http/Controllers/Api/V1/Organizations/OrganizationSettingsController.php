<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Organizations\UpdateOrganizationSettingsRequest;
use App\Http\Resources\V1\OrganizationSettingsResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrganizationSettingsController extends Controller
{
    public function __construct(private CurrentOrganization $currentOrganization) {}

    /**
     * The gym's settings, which every staff member sees.
     */
    public function show(): OrganizationSettingsResource
    {
        $organization = $this->currentOrganization->get();

        Gate::authorize('view', $organization);

        return new OrganizationSettingsResource($organization);
    }

    /**
     * Change what is sent: the language the gym's members get messages in,
     * unless a member chose their own (ADR 0034), and what each side gets for
     * bringing a friend, null for nothing (ADR 0076). Owners only.
     */
    public function update(UpdateOrganizationSettingsRequest $request): OrganizationSettingsResource
    {
        $organization = $this->currentOrganization->get();

        DB::transaction(function () use ($request, $organization): void {
            $organization->update($request->safe()->only('message_language'));

            if ($request->has('refer_a_friend')) {
                $terms = ReferralTerms::of($organization);
                $terms->set(
                    $request->has('refer_a_friend.reward') ? $request->input('refer_a_friend.reward') : $terms->reward,
                    $request->has('refer_a_friend.welcome') ? $request->input('refer_a_friend.welcome') : $terms->welcome,
                );
            }
        });

        return new OrganizationSettingsResource($organization);
    }
}

<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\HiddenFeature;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Rules\GymRule;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ShiftSettings;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Organizations\UpdateOrganizationSettingsRequest;
use App\Http\Resources\V1\OrganizationSettingsResource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrganizationSettingsController extends Controller
{
    public function __construct(private CurrentOrganization $currentOrganization, private Packages $packages) {}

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
     * unless a member chose their own (ADR 0034), what each side gets for
     * bringing a friend, null for nothing (ADR 0076), the most parts and
     * days receptionists may agree when a member pays in parts, 0 parts for
     * none (ADR 0077), and after how many minutes staff are late for a shift
     * (ADR 0079). `rules` changes those of the gym's numbers it names, and
     * `hidden_features` is every feature the gym doesn't use, an empty list
     * for none (ADR 0082). Owners only. Refer a friend, shifts, numbers and
     * features the gym's platform plan doesn't include are refused (`403
     * NOT_IN_PACKAGE`, ADR 0081).
     */
    public function update(UpdateOrganizationSettingsRequest $request, CurrentStaff $currentStaff): OrganizationSettingsResource
    {
        $organization = $this->currentOrganization->get();

        DB::transaction(function () use ($request, $organization, $currentStaff): void {
            if ($request->has('hidden_features')) {
                HiddenFeature::setTo($organization, Feature::listOf($request->array('hidden_features')), $currentStaff->get());
            }

            $organization->update($request->safe()->only('message_language'));

            if ($request->has('refer_a_friend')) {
                $this->packages->require(Feature::Offers);
                $terms = ReferralTerms::of($organization);
                $terms->set(
                    $request->has('refer_a_friend.reward') ? $request->input('refer_a_friend.reward') : $terms->reward,
                    $request->has('refer_a_friend.welcome') ? $request->input('refer_a_friend.welcome') : $terms->welcome,
                );
            }

            if ($request->has('pay_in_parts')) {
                $limits = AgreementLimits::of($organization);
                $limits->set(
                    $request->integer('pay_in_parts.most_parts', $limits->most_parts),
                    $request->integer('pay_in_parts.most_days', $limits->most_days),
                );
            }

            if ($request->has('shifts')) {
                $this->packages->require(Feature::Shifts);
                ShiftSettings::of($organization)->set($request->integer('shifts.late_after_minutes'));
            }

            if ($request->has('rules')) {
                $this->setRules($organization, $request->array('rules'), $currentStaff->get());
            }
        });

        return new OrganizationSettingsResource($organization);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function setRules(Organization $organization, array $values, Staff $by): void
    {
        foreach (array_keys($values) as $name) {
            $rule = GymRule::from($name);

            if (! $rule->isOfUse()) {
                throw $this->packages->refusalOf($rule->features()[0]);
            }
        }

        GymRules::of($organization)->set($values, $by);
    }
}

<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Shifts\Models\ShiftSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The gym's settings: its name, slug and time zone, and the language its
 * members get messages in unless they chose their own (ADR 0034), what the
 * member and the friend get for refer a friend (ADR 0076), what the desk may
 * agree when a member pays in parts (ADR 0077), after how many minutes staff
 * are late for a shift (ADR 0079), and what its platform plan includes: each
 * feature is `included`, `finishing` (no longer in the plan, but what is
 * there can be finished) or `not_included`, and each limit's `most` is null
 * for no limit (ADR 0081).
 *
 * @mixin Organization
 */
class OrganizationSettingsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $terms = ReferralTerms::of($this->resource);
        $limits = AgreementLimits::of($this->resource);

        return [
            'name' => $this->name,
            'slug' => $this->slug,
            'timezone' => $this->timezone,
            'message_language' => $this->message_language,
            'refer_a_friend' => ['on' => $terms->areOn(), 'reward' => $terms->reward, 'welcome' => $terms->welcome],
            'pay_in_parts' => ['most_parts' => $limits->most_parts, 'most_days' => $limits->most_days],
            'shifts' => ['late_after_minutes' => ShiftSettings::of($this->resource)->late_after_minutes],
            'package' => $this->package(app(Packages::class)),
        ];
    }

    /**
     * @return array{plan: string|null, features: array<string, 'included'|'finishing'|'not_included'>, limits: array<string, array{most: int|null, now: int}>}
     */
    private function package(Packages $packages): array
    {
        $package = $packages->of($this->resource);
        $features = [];
        $limits = [];

        foreach (Feature::cases() as $feature) {
            $features[$feature->value] = match (true) {
                $packages->includes($feature) => 'included',
                $packages->shows($feature) => 'finishing',
                default => 'not_included',
            };
        }

        foreach (Limit::cases() as $limit) {
            $limits[$limit->value] = ['most' => $package->limitOf($limit), 'now' => $packages->countOf($limit)];
        }

        return ['plan' => $package->planName, 'features' => $features, 'limits' => $limits];
    }
}

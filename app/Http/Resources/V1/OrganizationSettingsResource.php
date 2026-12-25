<?php

namespace App\Http\Resources\V1;

use App\Domains\Billing\Models\AgreementLimits;
use App\Domains\Memberships\Models\ReferralTerms;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Shifts\Models\ShiftSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The gym's settings: its name, slug and time zone, and the language its
 * members get messages in unless they chose their own (ADR 0034), what the
 * member and the friend get for refer a friend (ADR 0076), what the desk may
 * agree when a member pays in parts (ADR 0077), and after how many minutes
 * staff are late for a shift (ADR 0079).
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
        ];
    }
}

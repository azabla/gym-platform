<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Domains\Organizations\Tenancy\CurrentSupportVisit;
use Carbon\CarbonImmutable;
use Illuminate\Support\HtmlString;

/**
 * A platform admin in a gym's staff panel to help it (ADR 0048): they see it
 * as an owner would, but nothing can be changed. Every permission but seeing
 * is refused, and the database connection is read-only for their requests.
 */
final class SupportAccess
{
    /**
     * The only abilities granted during a support visit: seeing, never doing.
     */
    public const ABILITIES_TO_SEE = ['viewAny', 'view', 'export', 'seeEveryones', 'see-insight'];

    /**
     * How long after a visit an admin who comes back is told it ended,
     * rather than shown "not found".
     */
    public const ENDED_NOTICE_HOURS = 24;

    /**
     * The staff record the admin acts as: an owner of the gym, never saved.
     */
    public static function staffFor(User $admin, Organization $gym): Staff
    {
        $staff = new Staff;
        // As a staff record read from the database would be, so the policies' "is this the user" holds.
        $staff->setConnection($admin->getConnectionName());
        $staff->forceFill([
            'organization_id' => $gym->getKey(),
            'user_id' => $admin->getKey(),
            'role' => StaffRole::Owner,
        ]);
        $staff->setRelation('user', $admin);
        $staff->setRelation('organization', $gym);

        return $staff;
    }

    /**
     * Whether the admin visited the gym lately, open or not.
     */
    public static function visitedLately(User $admin, Organization $gym): bool
    {
        return $admin->is_platform_admin === true && SupportVisit::query()->acrossOrganizations()
            ->where('organization_id', $gym->getKey())
            ->where('user_id', $admin->getKey())
            ->where('started_at', '>', CarbonImmutable::now()->subHours(self::ENDED_NOTICE_HOURS))
            ->exists();
    }

    /**
     * The banner on every page of a support visit: read-only, until when,
     * and a button to end it now.
     */
    public static function bannerHtml(): ?HtmlString
    {
        $visit = app(CurrentSupportVisit::class)->get();

        if ($visit === null) {
            return null;
        }

        $gym = Organization::query()->findOrFail($visit->organization_id);

        return new HtmlString(view('staff-panel.support-banner', [
            'message' => __('Support access to :gym: you can look but not change anything, until :until.', [
                'gym' => $gym->name,
                'until' => $visit->ends_at->setTimezone($gym->timezone)->format('H:i'),
            ]),
            'endUrl' => route('support-access.end'),
            'endLabel' => __('End support access'),
        ])->render());
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Reports\Csv;
use App\Reports\ExpensesReport;
use App\Reports\MembershipsReport;
use App\Reports\MembersReport;
use App\Reports\PaymentsReport;
use App\Reports\Report;
use App\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A closed gym's owners download its data until it is erased (ADR 0048):
 * every member, and every membership, payment and expense since it opened,
 * as the reports give them. Outside the panel, which a closed gym refuses.
 */
class ClosedGymData extends Controller
{
    /** The files an owner can download, by the name in the link. */
    public const FILES = ['members', 'memberships', 'payments', 'expenses'];

    /**
     * The links for the closed gym's page: [label, url] each.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function linksFor(Organization $gym): array
    {
        $labels = [
            'members' => __('Members'),
            'memberships' => __('Memberships sold'),
            'payments' => __('Payments'),
            'expenses' => __('Expenses'),
        ];

        return array_map(fn (string $file): array => [
            'label' => $labels[$file],
            'url' => route('closed-gym.download', ['gym' => $gym->slug, 'file' => $file]),
        ], self::FILES);
    }

    public function __invoke(string $gym, string $file, CurrentOrganization $currentOrganization): StreamedResponse
    {
        $organization = Organization::query()->where('slug', $gym)->firstOrFail();
        $user = Auth::guard('staff_panel')->user();

        abort_unless(in_array($file, self::FILES, true), 404);
        abort_unless($organization->isClosed() && ! $organization->isErased(), 404);
        abort_unless($user instanceof User && Staff::query()->acrossOrganizations()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user->getKey())
            ->where('role', StaffRole::Owner)
            ->exists(), 403);

        // The file is written as it streams, so the gym stays current for the whole response.
        $currentOrganization->set($organization);

        return Csv::download(self::report($organization, $file));
    }

    private static function report(Organization $gym, string $file): Report
    {
        $sinceItOpened = new ReportPeriod(
            $gym,
            CarbonImmutable::parse(CarbonImmutable::parse($gym->created_at)->setTimezone($gym->timezone)->toDateString()),
            $gym->today(),
        );

        return match ($file) {
            'members' => new MembersReport($gym),
            'memberships' => new MembershipsReport($sinceItOpened),
            'payments' => new PaymentsReport($sinceItOpened),
            default => new ExpensesReport($sinceItOpened, andTheWholeGym: true),
        };
    }
}

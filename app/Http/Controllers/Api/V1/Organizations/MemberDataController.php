<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Reports\MemberData;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MemberDataController extends Controller
{
    /**
     * A copy of everything the gym holds about the member, as a ZIP to hand
     * them (ADR 0049): owners, and managers for members at their branches.
     * Each is noted in the money log.
     */
    public function __invoke(Member $member, CurrentOrganization $currentOrganization, CurrentStaff $currentStaff): BinaryFileResponse
    {
        Gate::authorize('downloadData', $member);

        $export = new MemberData($member, $currentOrganization->get());
        $path = $export->write();
        $member->logDataCopy($currentStaff->get());

        return response()->download($path, $export->filename(), ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}

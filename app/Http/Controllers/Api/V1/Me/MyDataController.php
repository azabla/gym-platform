<?php

namespace App\Http\Controllers\Api\V1\Me;

use App\Domains\Members\CurrentMember;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Http\Controllers\Controller;
use App\Reports\MemberData;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MyDataController extends Controller
{
    /**
     * A copy of everything this gym holds about me, as a ZIP: my details,
     * memberships, payments, visits, messages and photo (ADR 0049). At most
     * 3 an hour; each is noted in the gym's money log.
     */
    public function __invoke(CurrentMember $currentMember, CurrentOrganization $currentOrganization): BinaryFileResponse
    {
        $member = $currentMember->get();
        $export = new MemberData($member, $currentOrganization->get());
        $path = $export->write();
        $member->logDataCopy(null);

        return response()->download($path, $export->filename(), ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}

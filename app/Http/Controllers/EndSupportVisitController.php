<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\SupportVisit;
use App\Filament\Admin\Resources\Gyms\GymResource;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

/**
 * "End support access" on a support visit's banner (ADR 0048): the admin's
 * open visits end, they are signed out of the staff panel and go back to
 * the gym in the admin panel. Outside the panel, as the panel's own requests
 * are read-only during a visit.
 */
class EndSupportVisitController extends Controller
{
    public function __invoke(): RedirectResponse
    {
        $user = Auth::guard('staff_panel')->user();
        $lastGym = null;

        if ($user instanceof User) {
            $visits = SupportVisit::query()->acrossOrganizations()->where('user_id', $user->getKey())->open()->get();

            foreach ($visits as $visit) {
                $visit->end();
                $lastGym = $visit->organization_id;
            }

            Auth::guard('staff_panel')->logout();
        }

        return $lastGym === null
            ? redirect()->to(GymResource::getUrl('index', panel: 'admin'))
            : redirect()->to(GymResource::getUrl('view', ['record' => Organization::query()->findOrFail($lastGym)], panel: 'admin'));
    }
}

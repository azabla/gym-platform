<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Models\MonthPay;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * A payslip as a page to read or print (ADR 0080), inside the staff panel:
 * the person's own once it is paid, or one of someone whose pay the staff
 * member sees once it is approved.
 */
class PayslipController extends Controller
{
    public function __invoke(Request $request, CurrentOrganization $gym): View
    {
        $found = MonthPay::query()->with(['staff.user', 'lines'])->findOrFail((int) $request->route('pay'));

        // One they may not see is not found, so it doesn't tell who is paid.
        abort_unless(Gate::allows('seePayslip', $found), 404);

        return view('staff-panel.payslip', ['gym' => $gym->get(), 'pay' => $found, 'sheet' => $found->sheet()]);
    }
}

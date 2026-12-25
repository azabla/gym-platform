<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Reports\CheckInsReportRequest;
use App\Http\Requests\Api\V1\Reports\DailyClosingReportRequest;
use App\Http\Requests\Api\V1\Reports\DiscountsReportRequest;
use App\Http\Requests\Api\V1\Reports\LapsedMembersReportRequest;
use App\Http\Requests\Api\V1\Reports\LatePartsReportRequest;
use App\Http\Requests\Api\V1\Reports\LeadsReportRequest;
use App\Http\Requests\Api\V1\Reports\MembershipsReportRequest;
use App\Http\Requests\Api\V1\Reports\MembersReportRequest;
use App\Http\Requests\Api\V1\Reports\MembersWhoOweReportRequest;
use App\Http\Requests\Api\V1\Reports\MoneyLogReportRequest;
use App\Http\Requests\Api\V1\Reports\OverdueInvoicesReportRequest;
use App\Http\Requests\Api\V1\Reports\PaymentsReportRequest;
use App\Http\Requests\Api\V1\Reports\ReferralsReportRequest;
use App\Http\Requests\Api\V1\Reports\ShopSalesReportRequest;
use App\Http\Requests\Api\V1\Reports\StaffHoursReportRequest;
use App\Http\Requests\Api\V1\Reports\StockReportRequest;
use App\Http\Requests\Api\V1\Reports\TakingsByStaffReportRequest;
use App\Reports\CheckInsReport;
use App\Reports\Csv;
use App\Reports\DailyClosing;
use App\Reports\DailyClosingReport;
use App\Reports\DiscountsReport;
use App\Reports\HoursReport;
use App\Reports\LapsedMembersReport;
use App\Reports\LatePartsReport;
use App\Reports\LeadsReport;
use App\Reports\MembershipsReport;
use App\Reports\MembersReport;
use App\Reports\MembersWhoOweReport;
use App\Reports\MoneyLogReport;
use App\Reports\OverdueInvoicesReport;
use App\Reports\PaymentsReport;
use App\Reports\ReferralsReport;
use App\Reports\ShopSalesReport;
use App\Reports\StockReport;
use App\Reports\TakingsByStaffReport;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The gym's records as CSV files, for a period and the staff member's
 * branches. See ADR 0024.
 */
class ReportController extends Controller
{
    /**
     * Payments and refunds paid in the period, as a CSV file. Refunds are
     * negative; voided ones are listed and marked.
     */
    public function payments(PaymentsReportRequest $request): StreamedResponse
    {
        return Csv::download(new PaymentsReport($request->period(), $request->paymentMethod(), $request->memberId()));
    }

    /**
     * The money log for the period as a CSV file (ADR 0046, 0069): who did
     * what with the gym's money, optionally one staff member's, some
     * actions, or the flagged ones.
     */
    public function moneyLog(MoneyLogReportRequest $request, CurrentStaff $currentStaff): StreamedResponse
    {
        return Csv::download(new MoneyLogReport($request->period(), $currentStaff->get(), $request->staffId(), $request->actions(), $request->flagged()));
    }

    /**
     * What each staff member took in the period, by method: payments,
     * refunds, voids and the net, as a CSV file (ADR 0050).
     */
    public function takingsByStaff(TakingsByStaffReportRequest $request): StreamedResponse
    {
        return Csv::download(new TakingsByStaffReport($request->period()));
    }

    /**
     * Memberships sold in the period, with their price, what was paid and
     * what is owed, as a CSV file.
     */
    public function memberships(MembershipsReportRequest $request): StreamedResponse
    {
        return Csv::download(new MembershipsReport($request->period()));
    }

    /**
     * Memberships sold below their list price in the period, with what each
     * discount took off and where it came from (typed, promo code or
     * discount group), as a CSV file (ADR 0032).
     */
    public function discounts(DiscountsReportRequest $request): StreamedResponse
    {
        return Csv::download(new DiscountsReport($request->period()));
    }

    /**
     * Check-ins in the period, let in or turned away, as a CSV file.
     */
    public function checkIns(CheckInsReportRequest $request): StreamedResponse
    {
        return Csv::download(new CheckInsReport($request->period(), $request->result()));
    }

    /**
     * The gym's members as they are today, as a CSV file.
     */
    public function members(MembersReportRequest $request, CurrentOrganization $currentOrganization): StreamedResponse
    {
        return Csv::download(new MembersReport($currentOrganization->get(), $request->branchIds(), $request->search()));
    }

    /**
     * The leads added in the period: where they came from, where they stand,
     * their trial and how many days they took to join, as a CSV file (ADR
     * 0075).
     */
    public function leads(LeadsReportRequest $request): StreamedResponse
    {
        return Csv::download(new LeadsReport($request->period()));
    }

    /**
     * The friends members sent, recorded in the period: who sent them, their
     * first plan, and the code the member got for it, used or not, as a CSV
     * file (ADR 0076).
     */
    public function referrals(ReferralsReportRequest $request): StreamedResponse
    {
        return Csv::download(new ReferralsReport($request->period()));
    }

    /**
     * What each staff member worked in the period, from their clock-ins:
     * hours on the rota, worked and extra, times late or left early, and
     * shifts missed, as a CSV file (ADR 0079).
     */
    public function staffHours(StaffHoursReportRequest $request): StreamedResponse
    {
        return Csv::download(new HoursReport($request->period()));
    }

    /**
     * One branch's day for closing up, one figure a row, as a CSV file:
     * ?branch_id= (required) and ?date= (today unless given) (ADR 0050).
     */
    public function dailyClosing(DailyClosingReportRequest $request, CurrentOrganization $currentOrganization): StreamedResponse
    {
        return Csv::download(new DailyClosingReport(new DailyClosing($currentOrganization->get(), $request->branch(), $request->day())));
    }

    /**
     * Members whose last membership ended 30 to 90 days ago with nothing
     * since, to win back, as a CSV file (ADR 0050).
     */
    public function lapsedMembers(LapsedMembersReportRequest $request, CurrentOrganization $currentOrganization): StreamedResponse
    {
        return Csv::download(new LapsedMembersReport($currentOrganization->get(), $request->branchIds()));
    }

    /**
     * Every member who still owes money, the most owed first, with the
     * oldest unpaid membership, when they last paid, and what is late and
     * due next of parts agreed, as a CSV file (ADR 0050, 0077).
     */
    public function membersWhoOwe(MembersWhoOweReportRequest $request, CurrentOrganization $currentOrganization): StreamedResponse
    {
        return Csv::download(new MembersWhoOweReport($currentOrganization->get(), $request->branchIds()));
    }

    /**
     * Every invoice still owed on after its due date, the longest overdue
     * first, with the member's phone and what is still owed, as a CSV file
     * (ADR 0072).
     */
    public function overdueInvoices(OverdueInvoicesReportRequest $request, CurrentOrganization $currentOrganization): StreamedResponse
    {
        return Csv::download(new OverdueInvoicesReport($currentOrganization->get(), $request->branchIds()));
    }

    /**
     * Every sale paid in parts with one late, the longest late first, with
     * the member's phone, how much is late and what is still owed, as a CSV
     * file (ADR 0077).
     */
    public function lateParts(LatePartsReportRequest $request, CurrentOrganization $currentOrganization): StreamedResponse
    {
        return Csv::download(new LatePartsReport($currentOrganization->get(), $request->branchIds()));
    }

    /**
     * Every product sold at the desk shop in the period, one row a line,
     * with the cost and margin where a cost price is set, as a CSV file
     * (ADR 0073).
     */
    public function shopSales(ShopSalesReportRequest $request): StreamedResponse
    {
        return Csv::download(new ShopSalesReport($request->period()));
    }

    /**
     * Each product's stock at each branch over the period: at the start,
     * received, sold, back from voided sales, counted differences and at the
     * end, as a CSV file (ADR 0073).
     */
    public function stock(StockReportRequest $request): StreamedResponse
    {
        return Csv::download(new StockReport($request->period()));
    }
}

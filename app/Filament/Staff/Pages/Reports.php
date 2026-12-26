<?php

declare(strict_types=1);

namespace App\Filament\Staff\Pages;

use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Attendance\Models\CheckIn;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\Payment;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Training\Models\TrainerRate;
use App\Filament\Staff\Actions\DownloadInsightAction;
use App\Filament\Staff\Actions\DownloadReportAction;
use App\Filament\Staff\NavigationGroup;
use App\Filament\Staff\Support\TranslatesItsTitle;
use App\Insights\Insight;
use App\Reports\CheckInsReport;
use App\Reports\DiscountsReport;
use App\Reports\ExpensesReport;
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
use App\Reports\ReportPeriod;
use App\Reports\ShopSalesReport;
use App\Reports\StockReport;
use App\Reports\TakingsByStaffReport;
use App\Reports\TrainerPayReport;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

/**
 * Every report in one place, each a CSV file for a period and a branch, as
 * the lists and the API give them (ADR 0024, ADR 0032 and ADR 0033). A
 * report shows only to the roles allowed it.
 */
class Reports extends Page
{
    use TranslatesItsTitle;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentChartBar;

    protected static string|UnitEnum|null $navigationGroup = NavigationGroup::Reports;

    protected static ?int $navigationSort = 1;

    protected static ?string $title = 'Reports';

    protected ?string $subheading = 'Download any report as a CSV file, for a period and one of your branches or all of them. It opens in Excel or Google Sheets.';

    public static function canAccess(): bool
    {
        return collect([Payment::class, Expense::class, TrainerRate::class, Membership::class, CheckIn::class, Member::class, Lead::class, ActivityRecord::class, ClockIn::class])
            ->contains(fn (string $model): bool => Gate::allows('export', $model))
            || collect(Insight::cases())->contains(fn (Insight $insight): bool => Gate::allows('see-insight', $insight));
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 2])->schema([
                self::card(
                    __('Payments'),
                    __('Every payment and refund taken in the period, with method, transaction number, receipt and who took it.'),
                    Heroicon::OutlinedBanknotes,
                    DownloadReportAction::make('downloadPayments')
                        ->report(Payment::class, fn (ReportPeriod $period): PaymentsReport => new PaymentsReport($period)),
                    Payment::class,
                ),
                self::card(
                    __('Takings by staff'),
                    __('What each staff member took in the period, by method: payments, refunds, voids and the net to account for.'),
                    Heroicon::OutlinedUserCircle,
                    DownloadReportAction::make('downloadTakingsByStaff')
                        ->report(Payment::class, fn (ReportPeriod $period): TakingsByStaffReport => new TakingsByStaffReport($period)),
                    Payment::class,
                ),
                self::card(
                    __('Expenses'),
                    __('Every expense paid in the period, with category, branch, who was paid and who recorded it; voided ones marked.'),
                    Heroicon::OutlinedReceiptRefund,
                    DownloadReportAction::make('downloadExpenses')
                        ->report(Expense::class, fn (ReportPeriod $period): ExpensesReport => new ExpensesReport($period, Expense::figuresTakeInTheWholeGym(app(CurrentStaff::class)->get(), $period->branchIds))),
                    Expense::class,
                ),
                self::card(
                    __('Leads'),
                    __('Everyone who asked about joining in the period: where they came from, where they stand, their trial, and how many days they took to join.'),
                    Heroicon::OutlinedMegaphone,
                    DownloadReportAction::make('downloadLeads')
                        ->report(Lead::class, fn (ReportPeriod $period): LeadsReport => new LeadsReport($period)),
                    Lead::class,
                ),
                self::card(
                    __('Friends sent by members'),
                    __('Everyone a member sent, by the day it was recorded: who sent them, their first plan, and the code the member got for it, used or not.'),
                    Heroicon::OutlinedGift,
                    DownloadReportAction::make('downloadReferrals')
                        ->partOf(Feature::Offers)
                        ->report(Member::class, fn (ReportPeriod $period): ReferralsReport => new ReferralsReport($period)),
                    Member::class,
                ),
                self::card(
                    __('Shop sales'),
                    __('Every product sold at the shop in the period, one row a product, with the price, and the cost and margin where a cost price is set; voided sales marked.'),
                    Heroicon::OutlinedShoppingBag,
                    DownloadReportAction::make('downloadShopSales')
                        ->partOf(Feature::Shop)
                        ->report(Payment::class, fn (ReportPeriod $period): ShopSalesReport => new ShopSalesReport($period)),
                    Payment::class,
                ),
                self::card(
                    __('Stock'),
                    __('Each product at each branch over the period: how many at the start, received, sold, back from voided sales, the counted difference and how many at the end, with their worth at cost.'),
                    Heroicon::OutlinedCube,
                    DownloadReportAction::make('downloadStock')
                        ->partOf(Feature::Shop)
                        ->report(Payment::class, fn (ReportPeriod $period): StockReport => new StockReport($period)),
                    Payment::class,
                ),
                self::card(
                    __('Money log'),
                    __('Who did what with the gym\'s money in the period: payments, refunds, voids, sales, discounts, price changes, cash counts and expenses, with flagged ones marked.'),
                    Heroicon::OutlinedClipboardDocumentList,
                    DownloadReportAction::make('downloadMoneyLog')
                        ->report(ActivityRecord::class, fn (ReportPeriod $period): MoneyLogReport => new MoneyLogReport($period, app(CurrentStaff::class)->get())),
                    ActivityRecord::class,
                ),
                self::card(
                    __('Trainer pay'),
                    __('What each trainer earned for the sessions they gave in the period, with their pay a session, sessions completed and no-shows.'),
                    Heroicon::OutlinedWallet,
                    DownloadReportAction::make('downloadTrainerPay')
                        ->report(TrainerRate::class, fn (ReportPeriod $period): TrainerPayReport => new TrainerPayReport($period)),
                    TrainerRate::class,
                ),
                self::card(
                    __('Staff hours'),
                    __('What each person worked in the period, from their clock-ins: hours on the rota, worked and extra, times late or left early, and shifts missed.'),
                    Heroicon::OutlinedClock,
                    DownloadReportAction::make('downloadStaffHours')
                        ->report(ClockIn::class, fn (ReportPeriod $period): HoursReport => new HoursReport($period)),
                    ClockIn::class,
                ),
                self::card(
                    __('Memberships sold'),
                    __('Memberships sold in the period, at the desk or in the app, with price, what was paid and what is still owed.'),
                    Heroicon::OutlinedIdentification,
                    DownloadReportAction::make('downloadMemberships')
                        ->report(Membership::class, fn (ReportPeriod $period): MembershipsReport => new MembershipsReport($period)),
                    Membership::class,
                ),
                self::card(
                    __('Discounts'),
                    __('Every sale below its usual price, with what came off and why.'),
                    Heroicon::OutlinedReceiptPercent,
                    DownloadReportAction::make('downloadDiscounts')
                        ->report(Membership::class, fn (ReportPeriod $period): DiscountsReport => new DiscountsReport($period)),
                    Membership::class,
                ),
                self::card(
                    __('Check-ins'),
                    __('Every visit in the period, let in or turned away, with the time where the gym is and the reason.'),
                    Heroicon::OutlinedArrowRightEndOnRectangle,
                    DownloadReportAction::make('downloadCheckIns')
                        ->report(CheckIn::class, fn (ReportPeriod $period): CheckInsReport => new CheckInsReport($period)),
                    CheckIn::class,
                ),
                self::card(
                    __('Members'),
                    __('Every member as they are today: contact details, home branch, membership and what they owe.'),
                    Heroicon::OutlinedUsers,
                    DownloadReportAction::make('downloadMembers')
                        ->withoutAPeriod()
                        ->report(Member::class, fn (ReportPeriod $period): MembersReport => new MembersReport($period->gym, $period->branchIds)),
                    Member::class,
                ),
                self::card(
                    __('Members who owe'),
                    __('Every member who still owes money, the most owed first, with the oldest unpaid membership, when they last paid, and what is late and due next of parts agreed.'),
                    Heroicon::OutlinedExclamationCircle,
                    DownloadReportAction::make('downloadMembersWhoOwe')
                        ->withoutAPeriod()
                        ->report(Payment::class, fn (ReportPeriod $period): MembersWhoOweReport => new MembersWhoOweReport($period->gym, $period->branchIds)),
                    Payment::class,
                ),
                self::card(
                    __('Overdue invoices'),
                    __('Every invoice still owed on after its due date, the longest overdue first, with the member\'s phone and what is still owed.'),
                    Heroicon::OutlinedClock,
                    DownloadReportAction::make('downloadOverdueInvoices')
                        ->partOf(Feature::Invoices)
                        ->withoutAPeriod()
                        ->report(Payment::class, fn (ReportPeriod $period): OverdueInvoicesReport => new OverdueInvoicesReport($period->gym, $period->branchIds)),
                    Payment::class,
                ),
                self::card(
                    __('Late parts'),
                    __('Every sale paid in parts with one late, the longest late first, with the member\'s phone, how much is late and what is still owed.'),
                    Heroicon::OutlinedCalendarDays,
                    DownloadReportAction::make('downloadLateParts')
                        ->withoutAPeriod()
                        ->report(Payment::class, fn (ReportPeriod $period): LatePartsReport => new LatePartsReport($period->gym, $period->branchIds)),
                    Payment::class,
                ),
                self::card(
                    __('Members to win back'),
                    __('Members whose last membership ended 30 to 90 days ago with nothing since, with their last plan, phone and how often they came, to call.'),
                    Heroicon::OutlinedArrowUturnLeft,
                    DownloadReportAction::make('downloadLapsedMembers')
                        ->withoutAPeriod()
                        ->report(Member::class, fn (ReportPeriod $period): LapsedMembersReport => new LapsedMembersReport($period->gym, $period->branchIds)),
                    Member::class,
                ),
                ...array_map(fn (Insight $insight): Section => Section::make(__($insight->label()))
                    ->key("insight-{$insight->value}")
                    ->description(__($insight->description()).' '.__('One row a month over the last 3, 6 or 12 months.'))
                    ->icon(Heroicon::OutlinedPresentationChartLine)
                    ->footerActions([DownloadInsightAction::for($insight)->color('primary')])
                    ->visible(fn (): bool => Gate::allows('see-insight', $insight)), Insight::cases()),
            ]),
        ]);
    }

    /**
     * @param  class-string  $model
     */
    private static function card(string $heading, string $description, Heroicon $icon, DownloadReportAction $download, string $model): Section
    {
        return Section::make($heading)
            ->key((string) $download->getName())
            ->description($description)
            ->icon($icon)
            ->footerActions([$download->label(__('Download CSV'))->color('primary')])
            ->visible(fn (): bool => Gate::allows('export', $model) && $download->isInThePackage());
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Staff\Widgets;

use App\Dashboards\DiscountsGiven;
use App\Dashboards\StaffDashboard;
use App\Domains\Billing\Enums\AgreementStatus;
use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentAgreement;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Models\TrainingPackage;
use App\Filament\Staff\Resources\Expenses\ExpenseResource;
use App\Filament\Staff\Resources\Invoices\InvoiceResource;
use App\Filament\Staff\Resources\Members\MemberResource;
use App\Filament\Staff\Resources\Memberships\MembershipResource;
use App\Filament\Staff\Resources\PaymentAgreements\PaymentAgreementResource;
use App\Filament\Staff\Resources\PaymentLinks\PaymentLinkResource;
use App\Filament\Staff\Resources\Payments\PaymentResource;
use App\Filament\Staff\Resources\ShopSales\ShopSaleResource;
use App\Filament\Staff\Resources\Stock\StockResource;
use App\Filament\Staff\Widgets\Concerns\ReadsDashboardFilters;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Gate;

/**
 * Money taken and owed, for the roles that see the gym's money.
 */
class MoneyOverview extends StatsOverviewWidget
{
    use ReadsDashboardFilters;

    protected static ?int $sort = 1;

    public static function canView(): bool
    {
        return app(CurrentStaff::class)->get()->role->seesMoney();
    }

    /**
     * @return array<Stat>
     */
    protected function getStats(): array
    {
        $dashboard = app(StaffDashboard::class);
        $money = $dashboard->money($this->from(), $this->to(), $this->branchIds());
        $owed = $dashboard->owed($this->branchIds());

        /** @var Money $received */
        $received = $money['received'];
        /** @var Money $refunded */
        $refunded = $money['refunded'];
        /** @var Money $net */
        $net = $money['net'];
        /** @var array{count: int, amount: Money} $openLinks */
        $openLinks = $money['open_payment_links'];
        /** @var array{count: int, amount: Money} $refundsNeeded */
        $refundsNeeded = $money['refunds_needed'];

        $stats = [
            Stat::make(__('Taken'), $net->format())
                ->description(__('Received :received, refunded :refunded', ['received' => $received->format(), 'refunded' => $refunded->format()]))
                ->descriptionIcon(Heroicon::OutlinedBanknotes)
                ->color('success')
                ->chart($this->takingsOfTheLastWeek()),
            Stat::make(__('Owed'), $owed['total']->format())
                ->description(trans_choice('{0} No member owes|{1} By 1 member|[2,*] By :count members', $owed['members']))
                ->descriptionIcon(Heroicon::OutlinedExclamationCircle)
                ->color($owed['members'] > 0 ? 'warning' : 'gray')
                ->url(MemberResource::getUrl('index', ['filters' => ['owes' => ['isActive' => true]]])),
            Stat::make(__('Open payment links'), $openLinks['amount']->format())
                ->description(trans_choice('{0} None waiting|{1} 1 waiting to be paid|[2,*] :count waiting to be paid', $openLinks['count']))
                ->descriptionIcon(Heroicon::OutlinedLink)
                ->color($openLinks['count'] > 0 ? 'info' : 'gray')
                ->url(PaymentLinkResource::getUrl('index', ['filters' => ['status' => ['value' => PaymentLinkStatus::Pending->value]]])),
        ];

        // What of it was for personal training, for gyms that sell it (ADR 0052).
        if (TrainingPackage::query()->withTrashed()->exists()) {
            /** @var Money $trainingNet */
            $trainingNet = $money['training_net'];

            $stats[] = Stat::make(__('Taken for training'), $trainingNet->format())
                ->description(__('Of what was taken, for personal training'))
                ->descriptionIcon(Heroicon::OutlinedRectangleStack)
                ->color('success')
                ->url(PaymentResource::getUrl('index', ['filters' => ['paid_for' => ['value' => 'training']]]));
        }

        // What of it was for class passes, for gyms that sell them (ADR 0057).
        if (ClassPassType::query()->withTrashed()->exists()) {
            /** @var Money $classPassesNet */
            $classPassesNet = $money['class_passes_net'];

            $stats[] = Stat::make(__('Taken for class passes'), $classPassesNet->format())
                ->description(__('Of what was taken, for group class passes'))
                ->descriptionIcon(Heroicon::OutlinedTicket)
                ->color('success')
                ->url(PaymentResource::getUrl('index', ['filters' => ['paid_for' => ['value' => 'class_pass']]]));
        }

        // What of it was taken on invoices, for gyms that raise them (ADR 0071).
        if (Invoice::query()->exists()) {
            /** @var Money $invoicesNet */
            $invoicesNet = $money['invoices_net'];

            $stats[] = Stat::make(__('Taken on invoices'), $invoicesNet->format())
                ->description(__('Of what was taken, on invoices'))
                ->descriptionIcon(Heroicon::OutlinedDocumentText)
                ->color('success')
                ->url(PaymentResource::getUrl('index', ['filters' => ['paid_for' => ['value' => 'invoice']]]));

            $overdue = $dashboard->overdueInvoices($this->gym(), $this->branchIds());

            $stats[] = Stat::make(__('Overdue invoices'), $overdue['amount']->format())
                ->description(trans_choice('{0} None overdue|{1} Still owed on 1 invoice|[2,*] Still owed on :count invoices', $overdue['count']))
                ->descriptionIcon(Heroicon::OutlinedClock)
                ->color($overdue['count'] > 0 ? 'danger' : 'gray')
                ->url(InvoiceResource::getUrl('index', ['filters' => ['overdue' => ['isActive' => true]]]));
        }

        // What is late of what members agreed to pay in parts, once any do (ADR 0077).
        if (PaymentAgreement::query()->exists()) {
            $late = $dashboard->lateParts($this->gym(), $this->branchIds());

            $stats[] = Stat::make(__('Late parts'), $late['amount']->format())
                ->description(trans_choice('{0} Everyone pays on time|{1} On 1 sale paid in parts|[2,*] On :count sales paid in parts', $late['count']))
                ->descriptionIcon(Heroicon::OutlinedCalendarDays)
                ->color($late['count'] > 0 ? 'danger' : 'gray')
                ->url(PaymentAgreementResource::getUrl('index', ['filters' => ['status' => ['value' => AgreementStatus::Late->value]]]));
        }

        // What was paid at once at the desk shop, and what is running low, for gyms that sell (ADR 0073).
        if (Product::query()->exists()) {
            /** @var Money $shopNet */
            $shopNet = $money['shop_net'];

            $stats[] = Stat::make(__('Taken at the shop'), $shopNet->format())
                ->description(__('Of what was taken, paid at once at the shop'))
                ->descriptionIcon(Heroicon::OutlinedShoppingBag)
                ->color('success')
                ->url(ShopSaleResource::getUrl('index'));

            $runningLow = count(StockMovement::runningLow($this->branchIds()));

            $stats[] = Stat::make(__('Running low'), (string) $runningLow)
                ->description(trans_choice('{0} No product is running low|{1} 1 product to restock|[2,*] :count products to restock', $runningLow))
                ->descriptionIcon(Heroicon::OutlinedCube)
                ->color($runningLow > 0 ? 'warning' : 'gray')
                ->url(StockResource::getUrl('index', ['filters' => ['low' => ['isActive' => true]]]));
        }

        // What the gym spent in the period and the profit, for those who see expenses (ADR 0047).
        if (Gate::allows('export', Expense::class)) {
            $wholeGym = Expense::figuresTakeInTheWholeGym($this->staff(), $this->branchIds());
            $spent = Expense::totalsOf(Expense::query()
                ->where('paid_on', '>=', $this->from()->toDateString())
                ->where('paid_on', '<=', $this->to()->toDateString())
                ->atBranches($this->branchIds(), $wholeGym))['spent'];
            $profit = $net->subtract($spent);

            $stats[] = Stat::make(__('Spent'), $spent->format())
                ->description($wholeGym ? __('Expenses in the period') : __('At the branch, without whole-gym expenses'))
                ->descriptionIcon(Heroicon::OutlinedReceiptRefund)
                ->color('gray')
                ->url(ExpenseResource::getUrl('index'));
            $stats[] = Stat::make(__('Profit'), $profit->format())
                ->description(__('Taken less spent'))
                ->descriptionIcon($profit->isNegative() ? Heroicon::OutlinedArrowTrendingDown : Heroicon::OutlinedArrowTrendingUp)
                ->color($profit->isNegative() ? 'danger' : 'success');
        }

        // What came off list prices in the period, when anything did (ADR 0060).
        $discounts = app(DiscountsGiven::class)->between($this->gym(), $this->from(), $this->to(), $this->branchIds());

        if ($discounts['sales'] > 0) {
            $stats[] = Stat::make(__('Discounts given'), $discounts['amount']->format())
                ->description(trans_choice('{1} On 1 sale, mostly by :source|[2,*] On :count sales, mostly by :source', $discounts['sales'], ['source' => self::biggestSourceOf($discounts['by_source'])]))
                ->descriptionIcon(Heroicon::OutlinedReceiptPercent)
                ->color('warning')
                ->url(MembershipResource::getUrl('index'));
        }

        // Money Chapa took when nothing was due, still to give back (ADR 0031).
        if ($refundsNeeded['count'] > 0) {
            $stats[] = Stat::make(__('Refunds to make'), $refundsNeeded['amount']->format())
                ->description(trans_choice('{1} 1 payment link|[2,*] :count payment links', $refundsNeeded['count']))
                ->descriptionIcon(Heroicon::OutlinedArrowUturnLeft)
                ->color('danger')
                ->url(PaymentLinkResource::getUrl('index', ['filters' => ['status' => ['value' => PaymentLinkStatus::RefundNeeded->value]]]));
        }

        return $stats;
    }

    /**
     * Where most of the discounts came from, in the reader's language.
     *
     * @param  array<string, Money>  $bySource
     */
    private static function biggestSourceOf(array $bySource): string
    {
        $minors = array_map(fn (Money $amount): int => $amount->minor, $bySource);
        arsort($minors);
        $biggest = (string) array_key_first($minors);

        return match ($biggest) {
            'promo_code' => __('promo codes'),
            'discount_group' => __('discount groups'),
            default => __('typed discounts'),
        };
    }

    /**
     * What was taken on each of the seven days up to the period's end, for
     * the Taken stat's sparkline.
     *
     * @return list<float>
     */
    private function takingsOfTheLastWeek(): array
    {
        $trends = app(StaffDashboard::class)->trends($this->gym(), $this->to()->subDays(6), $this->to(), $this->branchIds(), seesMoney: true);

        /** @var list<array{date: string, net: Money}> $days */
        $days = $trends['takings_by_day'] ?? [];

        return array_map(fn (array $day): float => (float) $day['net']->toDecimal(), $days);
    }
}

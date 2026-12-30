<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Billing\Enums\InvoiceStatus;
use App\Domains\Billing\Enums\PaymentLinkStatus;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Billing\Models\Product;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Notifications\Sms\GymSmsCounts;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\GymUse;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Shared\Dates\ReadableDate;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Notifications\GymSmsAllowance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * What a gym uses of what platform plans include (ADR 0081): the records
 * each feature begins with, archived ones too, and its members with a
 * running membership, branches, staff and SMS this month.
 */
final class PackageUse implements GymUse
{
    public function __construct(private readonly CurrentOrganization $currentOrganization) {}

    /**
     * What there is once a gym has used the feature. Insights keep nothing.
     *
     * @return list<class-string<Model>>
     */
    private static function recordsOf(Feature $feature): array
    {
        return match ($feature) {
            Feature::Classes => [ClassType::class, ClassPassType::class],
            Feature::Training => [TrainingPackage::class],
            Feature::Progress => [Measurement::class, ProgressGoal::class],
            Feature::Shifts => [Shift::class],
            Feature::StaffPay => [PayTerms::class],
            Feature::Shop => [Product::class],
            Feature::Invoices => [Invoice::class, Charge::class],
            Feature::OnlinePayments => [ChapaAccount::class, PaymentLink::class],
            Feature::Offers => [PromoCode::class, DiscountGroup::class, Audience::class],
            Feature::Leads => [Lead::class],
            Feature::Insights => [],
        };
    }

    public function hasRecordsOf(Feature $feature, Organization $gym): bool
    {
        foreach (self::recordsOf($feature) as $model) {
            // The table itself, so archived records count.
            if (DB::table((new $model)->getTable())->where('organization_id', $gym->getKey())->exists()) {
                return true;
            }
        }

        return false;
    }

    public function openIn(Feature $feature, Organization $gym): array
    {
        return $this->currentOrganization->run($gym, fn (): array => array_values(array_filter($this->openAt($gym, $feature))));
    }

    /**
     * @return list<string|null>
     */
    private function openAt(Organization $gym, Feature $feature): array
    {
        $today = $gym->today();
        $counted = fn (string $text, int $count): ?string => $count === 0 ? null : trans_choice($text, $count, ['count' => number_format($count)]);

        return match ($feature) {
            Feature::Classes => [$this->classesPaidFor($gym)],
            Feature::Training => [$counted('{1} 1 member\'s training with sessions left|[2,*] :count members\' trainings with sessions left', TrainingPack::query()->notCancelled()
                ->where('ends_on', '>=', $today->toDateString())->withSessionCounts()->get()
                ->filter(fn (TrainingPack $pack): bool => $pack->sessionsLeft() > 0)->count())],
            Feature::Shifts => [
                $counted('{1} 1 person clocked in|[2,*] :count people clocked in', ClockIn::query()->counted()->whereNull('clocked_out_at')->count()),
                $counted('{1} 1 request for time off to answer|[2,*] :count requests for time off to answer', LeaveRequest::query()->waiting()->count()),
            ],
            Feature::StaffPay => [$this->payToFinish($gym)],
            Feature::Invoices => [$counted('{1} 1 invoice to be paid|[2,*] :count invoices to be paid', Invoice::query()
                ->where(fn (Builder $query) => $query->withStatus(InvoiceStatus::Open)->orWhere(fn (Builder $partPaid) => $partPaid->withStatus(InvoiceStatus::PartPaid)))->count())],
            Feature::OnlinePayments => [
                $counted('{1} 1 payment link waiting to be paid|[2,*] :count payment links waiting to be paid', PaymentLink::query()->pending()->count()),
                $counted('{1} 1 online payment to give back|[2,*] :count online payments to give back', PaymentLink::query()->where('status', PaymentLinkStatus::RefundNeeded)->count()),
            ],
            Feature::Offers => [
                $counted('{1} 1 promo code that can still be used|[2,*] :count promo codes that can still be used', PromoCode::query()
                    ->where(fn (Builder $query) => $query->whereNull('ends_on')->orWhere('ends_on', '>=', $today->toDateString()))
                    ->where(fn (Builder $query) => $query->whereNull('max_uses')->orWhereRaw(PromoCode::USES_SQL.' < promo_codes.max_uses'))->count()),
                $counted('{1} 1 offer scheduled|[2,*] :count offers scheduled', ScheduledOffer::query()->whereNull('sent_at')->whereNull('cancelled_at')->whereNull('not_given_at')->count()),
            ],
            Feature::Leads => [$counted('{1} 1 lead to follow up|[2,*] :count leads to follow up', Lead::query()->open()->count())],
            Feature::Progress, Feature::Shop, Feature::Insights => [],
        };
    }

    /**
     * Members book classes their pass or membership came with until it ends.
     */
    private function classesPaidFor(Organization $gym): ?string
    {
        $lastDay = ClassSchedule::lastDayStillUsed($gym);

        return $lastDay === null ? null : __('Classes members already paid for, until :date', ['date' => ReadableDate::long($lastDay, app()->getLocale())]);
    }

    /**
     * The pay of the month staff pay is switched off in and the months before
     * can be finished until the end of the month after; what is approved, as
     * long as it isn't paid.
     */
    private function payToFinish(Organization $gym): ?string
    {
        $approved = MonthPay::query()->whereNotNull('approved_at')->whereNull('paid_at')->count();

        if ($approved > 0) {
            return trans_choice('{1} 1 month\'s pay approved and not paid|[2,*] :count people\'s pay approved and not paid', $approved);
        }

        $lastMonth = (app(Packages::class)->lastDayOf(Feature::StaffPay, $gym) ?? $gym->today())->startOfMonth();
        $until = $lastMonth->addMonth()->endOfMonth();

        return $gym->today()->greaterThan($until) || PayTerms::query()->doesntExist()
            ? null
            : __('Pay of :month and before, until :date', ['month' => ReadableDate::month($lastMonth, app()->getLocale()), 'date' => ReadableDate::long($until, app()->getLocale())]);
    }

    public function countOf(Limit $limit, Organization $gym): int
    {
        return match ($limit) {
            Limit::Members => Membership::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->notCancelled()
                ->where('starts_on', '<=', $gym->today()->toDateString())
                ->where('ends_on', '>=', $gym->today()->toDateString())
                ->distinct()
                ->count('member_id'),
            Limit::Branches => Branch::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->count(),
            Limit::Staff => Staff::query()->acrossOrganizations()->where('organization_id', $gym->getKey())->count(),
            Limit::Sms => GymSmsCounts::of([(int) $gym->getKey() => GymSmsAllowance::monthOf($gym)])[(int) $gym->getKey()]['sent'],
        };
    }
}

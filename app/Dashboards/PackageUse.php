<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Billing\Models\Product;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\GymUse;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\ProgressGoal;
use App\Domains\Training\Models\TrainingPackage;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * What a gym uses of what platform plans include (ADR 0081): the records
 * each feature begins with, archived ones too, and its members with a
 * running membership, branches and staff.
 */
final class PackageUse implements GymUse
{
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
        };
    }
}

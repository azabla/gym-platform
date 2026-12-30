<?php

declare(strict_types=1);

namespace App\Filament\Staff\Support;

use App\Domains\Announcements\Models\RepeatingAnnouncement;
use App\Domains\Billing\Models\ChapaAccount;
use App\Domains\Billing\Models\Charge;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\PaymentLink;
use App\Domains\Billing\Models\Product;
use App\Domains\Billing\Models\RepeatingInvoice;
use App\Domains\Billing\Models\ShopSale;
use App\Domains\Billing\Models\StockMovement;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Audience;
use App\Domains\Memberships\Models\DiscountGroup;
use App\Domains\Memberships\Models\Lead;
use App\Domains\Memberships\Models\PromoCode;
use App\Domains\Memberships\Models\RepeatingOffer;
use App\Domains\Memberships\Models\ScheduledOffer;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Models\AuthorityPayment;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PaySettings;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\LeaveDay;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use App\Domains\Training\Models\Measurement;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use App\Domains\Training\Models\TrainingSession;
use App\Insights\Insight;
use Illuminate\Auth\Access\Response;

/**
 * What of each feature a gym's staff may do when its platform plan doesn't
 * include it (ADR 0081), for the staff panel and the staff API alike, asked
 * before any policy.
 *
 * - "see" is refused once the gym has nothing of the feature either, which
 *   also takes it out of the menu.
 * - "start" makes something new, and is refused as soon as the plan no
 *   longer includes it.
 * - "finish" uses up, pays, corrects or ends what is there, and is always
 *   left to the policy.
 *
 * Every ability of these models' policies must be in one of the three;
 * PackageAbilitiesTest checks it.
 */
final class PackageAbilities
{
    /**
     * By what the ability is about: the features it belongs to (any one of
     * them is enough) and its abilities.
     *
     * @return array<class-string, array{features: list<Feature>, see: list<string>, start: list<string>, finish: list<string>}>
     */
    public static function all(): array
    {
        return [
            ClassType::class => self::of([Feature::Classes], ['viewAny', 'view'], ['create'], ['update', 'delete']),
            ClassSchedule::class => self::of([Feature::Classes], ['viewAny'], ['create'], ['stop']),
            GroupClass::class => self::of([Feature::Classes], ['viewAny', 'view'], ['create'], ['update', 'run']),
            ClassPassType::class => self::of([Feature::Classes], ['viewAny', 'view'], ['create'], ['update', 'delete']),
            ClassPass::class => self::of([Feature::Classes], ['viewAny', 'view'], ['create'], ['cancel']),

            TrainingPackage::class => self::of([Feature::Training], ['viewAny', 'view'], ['create'], ['update', 'delete']),
            TrainingPack::class => self::of([Feature::Training], ['viewAny', 'view'], ['create'], ['book', 'cancel']),
            // Booking a session uses up a pack already sold.
            TrainingSession::class => self::of([Feature::Training], ['viewAny', 'view'], [], ['create', 'update']),
            TrainerRate::class => self::of([Feature::Training], ['viewAny', 'viewOwn', 'export'], [], ['create']),
            // Trainers' hours are their shifts too (ADR 0079).
            TrainerHour::class => self::of([Feature::Training, Feature::Shifts], ['viewAny'], [], ['setFor']),
            TrainerTimeOff::class => self::of([Feature::Training, Feature::Shifts], ['viewAny', 'seeReason'], [], ['addFor', 'delete']),

            Measurement::class => self::of([Feature::Progress], ['track'], ['record'], ['delete']),

            Shift::class => self::of([Feature::Shifts], ['viewAny', 'viewOwn'], ['manage'], ['correct']),
            LeaveDay::class => self::of([Feature::Shifts], ['seeLeave', 'seeLeaveOf'], ['setLeaveOf'], []),
            LeaveRequest::class => self::of([Feature::Shifts], [], ['askForLeave'], ['answerLeave', 'withdrawLeave']),
            ShiftSwap::class => self::of([Feature::Shifts], [], ['askToSwap'], ['acceptSwap', 'declineSwap', 'withdrawSwap', 'approveSwap']),
            ClockIn::class => self::of([Feature::Shifts], ['viewAny', 'view', 'export'], ['create'], ['correct']),
            ClockInScreen::class => self::of([Feature::Shifts], ['viewAny'], ['create'], ['delete']),

            // A month after the last one the plan included is refused by MonthPay itself.
            MonthPay::class => self::of([Feature::StaffPay], ['seePay', 'seePayOf', 'seeOwnPay', 'seePayslip'], ['changePaySettings'], ['setPay', 'payPerson', 'payAuthorities', 'approvePay']),
            PayTerms::class => self::of([Feature::StaffPay], ['seePay', 'seePayOf', 'seeOwnPay', 'seePayslip'], ['changePaySettings'], ['setPay', 'payPerson', 'payAuthorities', 'approvePay']),
            SalaryAdvance::class => self::of([Feature::StaffPay], ['seePay', 'seePayOf', 'seeOwnPay', 'seePayslip'], ['changePaySettings'], ['setPay', 'payPerson', 'payAuthorities', 'approvePay']),
            RepeatingAmount::class => self::of([Feature::StaffPay], ['seePay', 'seePayOf', 'seeOwnPay', 'seePayslip'], ['changePaySettings'], ['setPay', 'payPerson', 'payAuthorities', 'approvePay']),
            PaySettings::class => self::of([Feature::StaffPay], ['seePay', 'seePayOf', 'seeOwnPay', 'seePayslip'], ['changePaySettings'], ['setPay', 'payPerson', 'payAuthorities', 'approvePay']),
            AuthorityPayment::class => self::of([Feature::StaffPay], ['seePay', 'seePayOf', 'seeOwnPay', 'seePayslip'], ['changePaySettings'], ['setPay', 'payPerson', 'payAuthorities', 'approvePay']),

            Product::class => self::of([Feature::Shop], ['viewAny'], ['create', 'restore'], ['update', 'delete']),
            ShopSale::class => self::of([Feature::Shop], ['viewAny', 'view'], ['create'], ['void']),
            StockMovement::class => self::of([Feature::Shop], ['viewAny'], ['receive'], ['count']),

            Charge::class => self::of([Feature::Invoices], ['viewAny'], ['create', 'restore'], ['update', 'delete']),
            Invoice::class => self::of([Feature::Invoices], ['viewAny', 'view'], ['create'], ['pay', 'cancel']),
            RepeatingInvoice::class => self::of([Feature::Invoices], ['viewAny', 'view'], ['create'], ['update', 'stop']),

            ChapaAccount::class => self::of([Feature::OnlinePayments], ['view'], ['connect'], ['disconnect']),
            PaymentLink::class => self::of([Feature::OnlinePayments], ['viewAny', 'view'], ['create'], ['cancel', 'check', 'send', 'markRefunded']),

            PromoCode::class => self::of([Feature::Offers], ['viewAny', 'view'], ['create', 'createFor', 'giveTo', 'restore'], ['update', 'delete']),
            DiscountGroup::class => self::of([Feature::Offers], ['viewAny', 'view'], ['create', 'restore', 'assign'], ['update', 'delete']),
            ScheduledOffer::class => self::of([Feature::Offers], ['viewAny', 'view'], ['create'], ['update']),
            RepeatingOffer::class => self::of([Feature::Offers], ['viewAny', 'view'], ['create'], ['update']),
            // A repeating announcement always goes to a saved audience (ADR 0066).
            RepeatingAnnouncement::class => self::of([Feature::Offers], ['viewAny', 'view'], ['create'], ['update']),
            Audience::class => self::of([Feature::Offers], ['viewAny', 'view'], ['create', 'restore'], ['update', 'delete']),

            Lead::class => self::of([Feature::Leads], ['viewAny', 'view', 'export'], ['create'], ['update', 'delete']),

            Insight::class => self::of([Feature::Insights], ['see-insight'], [], []),
        ];
    }

    /**
     * Why the current gym's plan refuses the ability, or null to leave it to
     * the policy.
     *
     * @param  array<int|string, mixed>  $arguments  what the ability is asked about
     */
    public static function refusal(string $ability, array $arguments): ?Response
    {
        $about = reset($arguments);
        $of = is_object($about) ? $about::class : $about;

        if (! is_string($of) || ! app(CurrentOrganization::class)->has()) {
            return null;
        }

        $abilities = self::all()[$of] ?? null;

        if ($abilities === null) {
            return null;
        }

        $packages = app(Packages::class);
        $isRefused = match (true) {
            in_array($ability, $abilities['start'], true) => ! self::any($abilities['features'], $packages->includes(...)),
            in_array($ability, $abilities['see'], true) => ! self::any($abilities['features'], $packages->shows(...)),
            default => false,
        };

        if (! $isRefused) {
            return null;
        }

        $refusal = $packages->refusalOf($abilities['features'][0]);

        return Response::deny($refusal->getMessage(), $refusal->apiCode);
    }

    /**
     * @param  list<Feature>  $features
     * @param  callable(Feature): bool  $has
     */
    private static function any(array $features, callable $has): bool
    {
        foreach ($features as $feature) {
            if ($has($feature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<Feature>  $features
     * @param  list<string>  $see
     * @param  list<string>  $start
     * @param  list<string>  $finish
     * @return array{features: list<Feature>, see: list<string>, start: list<string>, finish: list<string>}
     */
    private static function of(array $features, array $see, array $start, array $finish): array
    {
        return ['features' => $features, 'see' => $see, 'start' => $start, 'finish' => $finish];
    }
}

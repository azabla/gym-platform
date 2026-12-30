<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Training\Models\TrainerHour;
use App\Filament\Staff\Pages\Reports;
use App\Filament\Staff\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Staff\Resources\Branches\Pages\CreateBranch;
use App\Filament\Staff\Resources\Branches\Pages\EditBranch;
use App\Filament\Staff\Resources\ClassTypes\ClassTypeResource;
use App\Filament\Staff\Resources\Expenses\Pages\ViewExpense;
use App\Filament\Staff\Resources\Members\Pages\CreateMember;
use App\Filament\Staff\Resources\Members\Pages\EditMember;
use App\Filament\Staff\Resources\Members\Pages\ViewMember;
use App\Filament\Staff\Resources\Memberships\Pages\ViewMembership;
use App\Filament\Staff\Resources\Payments\Pages\ViewPayment;
use App\Filament\Staff\Resources\Plans\Pages\CreatePlan;
use App\Filament\Staff\Resources\Plans\Pages\EditPlan;
use App\Filament\Staff\Resources\Staff\Pages\CreateStaff;
use App\Filament\Staff\Resources\Staff\Pages\EditStaff;
use App\Filament\Staff\Support\PackageAbilities;
use App\Insights\Insight;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

beforeEach(function () {
    $this->gym = Organization::factory()->create();
    $this->putOn = fn (Feature ...$features) => GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->including(array_values($features))->create()));
});

/**
 * Every class in the panel's pages and widgets that a gym's staff may open.
 *
 * @return list<class-string>
 */
function pagesAndWidgetsOpenNow(): array
{
    $panel = Filament::getPanel('staff');
    $open = [];

    foreach ($panel->getResources() as $resource) {
        if ($resource::canViewAny()) {
            $open[] = $resource;
        }
    }

    foreach ($panel->getPages() as $page) {
        if ($page::canAccess()) {
            $open[] = $page;
        }
    }

    return $open;
}

it('knows every ability of each feature\'s policies', function () {
    foreach (PackageAbilities::all() as $about => $abilities) {
        if ($about === Insight::class) {
            continue;
        }

        $policy = Gate::getPolicyFor($about);
        $listed = [...$abilities['see'], ...$abilities['start'], ...$abilities['finish']];
        $has = array_map(fn (ReflectionMethod $method): string => $method->getName(), array_filter(
            (new ReflectionClass($policy))->getMethods(ReflectionMethod::IS_PUBLIC),
            fn (ReflectionMethod $method): bool => ! $method->isConstructor(),
        ));
        sort($listed);
        sort($has);

        expect($listed)->toBe(array_values($has), 'Say in PackageAbilities what the abilities of '.$policy::class.' do.');
    }
});

it('covers every model of a feature\'s domain that has a policy', function () {
    $always = ['Announcement', 'CashCount', 'CashHandover', 'Expense', 'ExpenseCategory', 'Payment', 'PaymentAgreement', 'RepeatingExpense'];

    foreach (['Classes', 'Training', 'Shifts', 'Payroll', 'Billing', 'Announcements'] as $domain) {
        foreach (glob(app_path("Domains/{$domain}/Models/*.php")) ?: [] as $file) {
            $model = "App\\Domains\\{$domain}\\Models\\".basename($file, '.php');

            if (Gate::getPolicyFor($model) !== null && ! in_array(class_basename($model), $always, true)) {
                expect(PackageAbilities::all())->toHaveKey($model);
            }
        }
    }
});

it('hides what the plan doesn\'t include from everyone\'s menu, and keeps the rest', function (StaffRole $role) {
    actingAsStaffInPanel($this->gym, $role);
    $withEverything = pagesAndWidgetsOpenNow();
    ($this->putOn)();
    $withTheBasics = pagesAndWidgetsOpenNow();
    $hidden = array_map(class_basename(...), array_values(array_diff($withEverything, $withTheBasics)));
    $kept = array_map(class_basename(...), $withTheBasics);

    expect($kept)->toContain('MemberResource', 'CheckInResource', 'Dashboard', 'Inbox')
        ->and(array_intersect($kept, [
            'ClassTypeResource', 'ClassScheduleResource', 'GroupClassResource', 'ClassPassTypeResource', 'ClassPassResource',
            'TrainingPackageResource', 'TrainingPackResource', 'TrainingSessionResource', 'TrainerHours', 'TrainerPay', 'MyEarnings',
            'WeeklyRota', 'MyShifts', 'ClockIns', 'ClockInScreens', 'Hours', 'ShiftRequests', 'LeavePage', 'StaffPay', 'MyPay',
            'ProductResource', 'StockResource', 'ShopSaleResource', 'StockMovementResource',
            'InvoiceResource', 'ChargeResource', 'RepeatingInvoiceResource', 'OnlinePayments', 'PaymentLinkResource',
            'PromoCodeResource', 'DiscountGroupResource', 'ScheduledOfferResource', 'RepeatingOfferResource', 'AudienceResource', 'RepeatingAnnouncementResource',
            'LeadResource', 'Insights',
        ]))->toBe([])
        ->and($hidden)->not->toBe([]);
})->with(StaffRole::cases());

it('keeps a feature it has something of in the menu, to finish and not to start', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $yoga = ClassType::factory()->for($this->gym)->create();
    ($this->putOn)(Feature::Leads);

    expect(ClassTypeResource::canViewAny())->toBeTrue()
        ->and(ClassTypeResource::canCreate())->toBeFalse()
        ->and(Gate::allows('update', $yoga))->toBeTrue()
        ->and(Gate::allows('viewAny', ClassPassType::class))->toBeTrue()
        ->and(Gate::inspect('create', ClassPassType::class)->message())->toBe('The gym\'s platform plan doesn\'t include this: Group classes. An owner can ask for a bigger plan.')
        ->and(Gate::inspect('create', ClassPassType::class)->code())->toBe('NOT_IN_PACKAGE');
});

it('leaves trainers\' hours to gyms with training or shifts', function (Feature $feature, bool $sees) {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    ($this->putOn)($feature);

    expect(Gate::allows('viewAny', TrainerHour::class))->toBe($sees);
})->with([[Feature::Training, true], [Feature::Shifts, true], [Feature::Shop, false]]);

/**
 * What the pages say about features the smallest plan lacks, by page.
 *
 * @param  array<string, string>  $pages  each page's HTML
 * @return array<string, list<string>>
 */
function wordsOfWhatIsMissing(array $pages): array
{
    $words = '/\b(class(es)?|training|trainers?|promo|discount group|invoice|shop|stock|leads?|trials?|shifts?|clock|rota|insights?|payment link|chapa|audience|refer|measurements?|goals?)\b/i';
    $found = [];

    foreach ($pages as $name => $html) {
        $text = (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('#<(script|style)\b.*?</\1>#s', ' ', $html))));
        // The desk counts its cash at the end of a shift with or without a rota, and Trainer is a role anyone may have.
        $text = str_replace(['at the end of a shift', 'Trainer Accountant', 'Accountant Trainer', 'Receptionist Trainer'], '', $text);
        preg_match_all($words, $text, $matches, PREG_OFFSET_CAPTURE);
        $found[$name] = array_map(fn (array $match): string => substr($text, max(0, $match[1] - 60), 120), $matches[0]);
    }

    return array_filter($found);
}

it('opens every page and widget of a gym on the smallest plan without a word of what it lacks', function (StaffRole $role) {
    actingAsStaffInPanel($this->gym, $role);
    ($this->putOn)();
    $panel = Filament::getPanel('staff');
    $pages = [];

    foreach ($panel->getResources() as $resource) {
        if ($resource::canViewAny()) {
            $pages[class_basename($resource)] = Livewire::test($resource::getPages()['index']->getPage())->html();
        }
    }

    foreach ([...$panel->getPages(), ...$panel->getWidgets()] as $class) {
        if (method_exists($class, 'canAccess') ? $class::canAccess() : $class::canView()) {
            $pages[class_basename($class)] = Livewire::test($class)->html();
        }
    }

    // What the platform charges the gym is an invoice too, and owners see what their plan lacks on its own page.
    unset($pages['PlatformBill'], $pages['PlatformPlanPage']);

    expect(wordsOfWhatIsMissing($pages))->toBe([]);
})->with(StaffRole::cases());

it('opens the forms and pages of what every gym has without a word of what it lacks', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    $branch = Branch::factory()->for($this->gym)->create(['name' => 'Bole']);
    $member = Member::factory()->for($branch, 'homeBranch')->create();
    $plan = Plan::factory()->for($this->gym)->create(['name' => 'Monthly', 'description' => null]);
    $membership = Membership::factory()->for($member)->for($plan)->create();
    $payment = Payment::factory()->for($membership)->create();
    $expense = Expense::factory()->for($this->gym)->create();
    $person = Staff::factory()->for($this->gym)->create(['role' => StaffRole::Receptionist]);
    ($this->putOn)();
    $pages = [];

    foreach ([
        [CreateMember::class, null], [ViewMember::class, $member], [EditMember::class, $member],
        [CreatePlan::class, null], [EditPlan::class, $plan], [ViewMembership::class, $membership], [ViewPayment::class, $payment],
        [CreateBranch::class, null], [EditBranch::class, $branch], [CreateStaff::class, null], [EditStaff::class, $person],
        [CreateAnnouncement::class, null], [ViewExpense::class, $expense],
    ] as [$page, $record]) {
        $pages[class_basename($page)] = Livewire::test($page, $record === null ? [] : ['record' => $record->getKey()])->assertOk()->html();
    }

    expect(wordsOfWhatIsMissing($pages))->toBe([]);
});

it('leaves out reports of what the plan lacks', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(Reports::class)->assertSee('Shop sales')->assertSee('Staff hours')->assertSee('Overdue invoices');
    ($this->putOn)();

    Livewire::test(Reports::class)
        ->assertSee('Money log')
        ->assertDontSee('Shop sales')
        ->assertDontSee('Staff hours')
        ->assertDontSee('Friends sent by members')
        ->assertDontSee('Overdue invoices');
});

<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\PlatformBilling\Enums\PlanRequestOutcome;
use App\Domains\PlatformBilling\Exceptions\BillingRefused;
use App\Domains\PlatformBilling\Exceptions\PlanRequestRefused;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlanRequest;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Admin\Resources\Gyms\Pages\ViewGym;
use App\Filament\Admin\Resources\PlanRequests\Pages\ListPlanRequests;
use App\Filament\Admin\Resources\PlanRequests\PlanRequestResource;
use App\Filament\Staff\Pages\PlatformPlanPage;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * Owners see what their platform plan includes and ask for another, and
 * platform admins accept or decline (ADR 0081).
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->starter = PlatformPlan::factory()->including([Feature::Classes, Feature::Shop], [Limit::Members->value => 100])->create(['name' => 'Starter', 'monthly_price' => Money::of('1,000')]);
    $this->premium = PlatformPlan::factory()->including([Feature::Classes, Feature::Training, Feature::Offers])->create(['name' => 'Premium', 'monthly_price' => Money::of('4,000'), 'discount_12_months' => 15]);
    $this->bill = fn (?Money $price = null) => GymSubscription::start($this->gym, new SubscriptionTerms($this->starter, $price), firstBillingDay: CarbonImmutable::parse('2026-12-10'));
    $this->in = fn (string $action, PlatformPlan|string $where): TestAction => TestAction::make($action)->schemaComponent($where instanceof PlatformPlan ? 'plan-'.$where->id : $where, schema: 'content');
});

it('shows owners what the gym has, how much of it is used and what other plans add', function () {
    ($this->bill)(Money::of('900'));
    PlatformPlan::factory()->retired()->create(['name' => 'Old']);
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Branch::factory()->for($this->gym)->create();

    Livewire::test(PlatformPlanPage::class)
        ->assertSeeInOrder(['What the gym has on Starter', 'Group classes', 'Included', 'Personal training', 'Not included'])
        ->assertSeeInOrder(['Members with a running membership', '0 of 100', 'Branches', '1, no limit'])
        ->assertSeeInOrder(['Starter', 'Your plan', '900.00 ETB a month', 'Premium', '4,000.00 ETB a month', '12 months: 15% off', 'More than your plan', 'Personal training', 'Offers and discounts', 'Not in it, but in yours', 'Desk shop'])
        ->assertDontSee(['Old', 'Your request']);
});

it('is for owners only', function (StaffRole $role) {
    ($this->bill)();
    actingAsStaffInPanel($this->gym, $role);

    Livewire::test(PlatformPlanPage::class)->assertForbidden();
})->with([StaffRole::Manager, StaffRole::Accountant, StaffRole::Receptionist, StaffRole::Trainer]);

it('lets an owner ask for a plan once, see what would change, and take it back', function () {
    ($this->bill)();
    $this->artisan('platform-billing:run');
    $owner = actingAsStaffInPanel($this->gym, StaffRole::Owner);

    Livewire::test(PlatformPlanPage::class)
        ->mountAction(($this->in)('ask', $this->premium))
        ->assertMountedActionModalSee(['Opens at once: Personal training, Offers and discounts', 'Ends after 9 January 2027: Desk shop'])
        ->fillForm(['note' => 'We open in Bole'])
        ->callMountedAction()
        ->assertNotified('Request sent to the platform.')
        ->assertRedirect(PlatformPlanPage::getUrl());

    $request = PlanRequest::query()->sole();
    expect($request->plan->is($this->premium))->toBeTrue()
        ->and($request->askedBy->is($owner))->toBeTrue()
        ->and($request->note)->toBe('We open in Bole')
        ->and(app(Packages::class)->includes(Feature::Training))->toBeFalse()
        ->and(fn () => PlanRequest::ask($owner, $this->premium))->toThrow(PlanRequestRefused::class, 'already asked');

    Livewire::test(PlatformPlanPage::class)
        ->assertSee('You asked for Premium on 10 December 2026.')
        ->assertActionDisabled(($this->in)('ask', $this->premium))
        ->callAction(($this->in)('withdraw', 'request'))
        ->assertNotified('Request taken back.')
        ->assertRedirect(PlatformPlanPage::getUrl());
    expect($request->refresh()->outcome)->toBe(PlanRequestOutcome::Withdrawn);

    Livewire::test(PlatformPlanPage::class)->assertDontSee('You asked for Premium')->assertActionEnabled(($this->in)('ask', $this->premium));
});

it('refuses a request for its own plan, a retired one, or from a gym that isn\'t billed', function () {
    $owner = Staff::factory()->for($this->gym)->owner()->create();

    expect(fn () => PlanRequest::ask($owner, $this->premium))->toThrow(PlanRequestRefused::class, 'isn\'t billed');

    ($this->bill)();
    $this->premium->retire();

    expect(fn () => PlanRequest::ask($owner, $this->starter))->toThrow(PlanRequestRefused::class, 'on this plan already')
        ->and(fn () => PlanRequest::ask($owner, $this->premium))->toThrow(PlanRequestRefused::class, 'isn\'t offered');
});

it('lets an admin accept a request, which changes the plan at once', function () {
    ($this->bill)(Money::of('900'));
    $request = PlanRequest::ask(Staff::factory()->for($this->gym)->owner()->create(), $this->premium, 'We open in Bole');
    $admin = actingAsPlatformAdminInPanel();

    expect(PlanRequestResource::getNavigationBadge())->toBe('1');
    Livewire::test(ViewGym::class, ['record' => $this->gym->id])->assertSee('Premium, on 10 Dec 2026');
    Livewire::test(ListPlanRequests::class)
        ->assertCanSeeTableRecords([$request])
        ->assertTableColumnStateSet('plan_now', 'Starter', $request)
        ->assertSee('We open in Bole')
        ->mountTableAction('accept', $request)
        // The price agreed for the old plan isn't carried over.
        ->assertTableActionDataSet(['plan' => $this->premium->id, 'monthly_price_override' => null])
        ->setTableActionData(['monthly_price_override' => '3,500'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $subscription = GymSubscription::of($this->gym);
    expect($subscription?->plan->is($this->premium))->toBeTrue()
        ->and($subscription?->monthlyPrice()->format())->toBe('3,500.00 ETB')
        ->and($request->refresh()->outcome)->toBe(PlanRequestOutcome::Accepted)
        ->and($request->answered_by_user_id)->toBe($admin->id)
        ->and(app(Packages::class)->includes(Feature::Training, $this->gym))->toBeTrue()
        ->and(PlanRequestResource::getNavigationBadge())->toBeNull()
        ->and(fn () => $request->accept(new SubscriptionTerms($this->premium), User::factory()->create()))->toThrow(BillingRefused::class, 'already answered');
});

it('lets an admin decline a request, and shows the owner why', function () {
    ($this->bill)();
    $request = PlanRequest::ask(Staff::factory()->for($this->gym)->owner()->create(), $this->premium);
    actingAsPlatformAdminInPanel();

    Livewire::test(ListPlanRequests::class)
        ->callTableAction('decline', $request, ['reason' => ''])
        ->assertHasTableActionErrors(['reason' => 'required']);
    Livewire::test(ListPlanRequests::class)
        ->callTableAction('decline', $request, ['reason' => 'Please pay the open invoice first.'])
        ->assertHasNoTableActionErrors()
        ->filterTable('status', 'waiting')
        ->assertCanNotSeeTableRecords([$request])
        ->filterTable('status', 'declined')
        ->assertCanSeeTableRecords([$request]);
    expect(GymSubscription::of($this->gym)?->plan->is($this->starter))->toBeTrue();

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(PlatformPlanPage::class)
        ->assertSee(['You asked for Premium on 10 December 2026, and the platform didn\'t accept it.', 'Please pay the open invoice first.'])
        ->assertActionEnabled(($this->in)('ask', $this->premium));
});

it('accepts the request when the gym is moved to that plan by hand, and leaves it waiting for another plan', function () {
    ($this->bill)();
    $standard = PlatformPlan::factory()->create(['name' => 'Standard']);
    $request = PlanRequest::ask(Staff::factory()->for($this->gym)->owner()->create(), $this->premium);

    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($standard));
    expect($request->refresh()->isWaiting())->toBeTrue();

    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->premium));
    expect($request->refresh()->outcome)->toBe(PlanRequestOutcome::Accepted);
});

it('shows a gym that isn\'t billed or is on its trial that it has everything', function () {
    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(PlatformPlanPage::class)->assertSee('so it has everything.')->assertDontSee('Ask for this plan');

    GymSubscription::start($this->gym, new SubscriptionTerms($this->starter), trialDays: 30);
    Livewire::test(PlatformPlanPage::class)
        ->assertSee(['it has everything until 8 January 2027', 'Until 8 January 2027'])
        ->assertActionVisible(($this->in)('ask', $this->premium));
    expect(GymInvoice::query()->exists())->toBeFalse();
});

<?php

declare(strict_types=1);

use App\Domains\Classes\Models\ClassType;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Exceptions\NotInPackage;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\Organizations\Packages\Packages;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    $this->gym = Organization::factory()->create();
    $this->small = PlatformPlan::factory()->including([Feature::Leads], [Limit::Members->value => 2, Limit::Staff->value => 5])->create(['name' => 'Small']);
    $this->big = PlatformPlan::factory()->including([Feature::Classes, Feature::Leads], [Limit::Members->value => 10])->create(['name' => 'Big']);
    app(CurrentOrganization::class)->set($this->gym);
});

function packages(): Packages
{
    return app(Packages::class);
}

function otherGymOn(PlatformPlan $plan): Organization
{
    $gym = Organization::factory()->create();
    app(CurrentOrganization::class)->run($gym, fn () => GymSubscription::start($gym, new SubscriptionTerms($plan)));

    return $gym;
}

it('gives a gym that isn\'t billed everything', function () {
    expect(packages()->of()->features)->toBe(Feature::cases())
        ->and(packages()->of()->planName)->toBeNull()
        ->and(packages()->roomFor(Limit::Members))->toBeNull()
        ->and(packages()->lastDayOf(Feature::Classes))->toBeNull();
});

it('gives a gym on its trial everything until the trial ends, then what its plan has', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->small), trialDays: 10);

    expect(packages()->of()->features)->toBe(Feature::cases())
        ->and(packages()->of()->trialEndsOn?->toDateString())->toBe('2026-12-10')
        ->and(packages()->of()->endOf(Feature::Classes)?->toDateString())->toBe('2026-12-10')
        ->and(packages()->of()->endOf(Feature::Leads))->toBeNull()
        ->and(packages()->roomFor(Limit::Members))->toBeNull();

    $this->travelTo(CarbonImmutable::parse('2026-12-11 00:30', 'Africa/Addis_Ababa'));

    expect(packages()->of()->features)->toBe([Feature::Leads])
        ->and(packages()->of()->trialEndsOn)->toBeNull()
        ->and(packages()->roomFor(Limit::Members))->toBe(2)
        ->and(packages()->lastDayOf(Feature::Classes)?->toDateString())->toBe('2026-12-10');
});

it('opens a bigger plan\'s features at once', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->small));
    GymInvoice::issueNext($this->gym);

    expect(packages()->includes(Feature::Classes))->toBeFalse();

    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->big));

    expect(packages()->includes(Feature::Classes))->toBeTrue()
        ->and(packages()->of()->limitOf(Limit::Members))->toBe(10)
        ->and(packages()->of()->endsOn)->toBe([]);
});

it('keeps a bigger plan\'s features and limits to the end of the time it was invoiced for', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->big));
    GymInvoice::issueNext($this->gym);
    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->small));

    expect(packages()->includes(Feature::Classes))->toBeTrue()
        ->and(packages()->of()->endOf(Feature::Classes)?->toDateString())->toBe('2026-12-31')
        ->and(packages()->of()->limitOf(Limit::Members))->toBe(10)
        ->and(packages()->of()->limitOf(Limit::Staff))->toBeNull()
        ->and($this->big->gymsOnIt())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2027-01-01 00:30', 'Africa/Addis_Ababa'));

    expect(packages()->of()->features)->toBe([Feature::Leads])
        ->and(packages()->of()->limitOf(Limit::Members))->toBe(2)
        ->and(packages()->of()->limitOf(Limit::Staff))->toBe(5)
        ->and(packages()->lastDayOf(Feature::Classes)?->toDateString())->toBe('2026-12-31');

    $this->travelTo(CarbonImmutable::parse('2027-01-03 10:00', 'Africa/Addis_Ababa'));

    expect($this->big->gymsOnIt())->toBe(0);
});

it('ends them at once when the invoice for that time is voided', function () {
    $admin = actingAsPlatformAdminInPanel();
    GymSubscription::start($this->gym, new SubscriptionTerms($this->big));
    $invoice = GymInvoice::issueNext($this->gym);
    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->small));
    $invoice?->void($admin, 'Wrong plan');

    expect(packages()->of()->features)->toBe([Feature::Leads]);
});

it('gives nothing extra for a bigger plan the gym was moved off before an invoice', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->small));
    GymInvoice::issueNext($this->gym);
    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->big));
    GymSubscription::of($this->gym)?->change(new SubscriptionTerms($this->small));

    expect(packages()->of()->features)->toBe([Feature::Leads]);
});

it('is finishing a feature its plan lacks while it has records of it, archived ones too', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->small));

    expect(packages()->isFinishing(Feature::Classes))->toBeFalse()
        ->and(packages()->shows(Feature::Classes))->toBeFalse()
        ->and(packages()->isFinishing(Feature::Leads))->toBeFalse()
        ->and(packages()->shows(Feature::Leads))->toBeTrue()
        ->and(fn () => packages()->require(Feature::Classes))->toThrow(NotInPackage::class, 'Group classes');

    ClassType::factory()->for($this->gym)->create()->delete();
    packages()->forget();

    expect(packages()->isFinishing(Feature::Classes))->toBeTrue()
        ->and(packages()->shows(Feature::Classes))->toBeTrue()
        ->and(packages()->shows(Feature::Shop))->toBeFalse()
        ->and(packages()->isFinishing(Feature::Classes, otherGymOn($this->small)))->toBeFalse();
});

it('looks for records of every feature without failing', function () {
    foreach (Feature::cases() as $feature) {
        GymSubscription::query()->acrossOrganizations()->delete();
        $plan = PlatformPlan::factory()->including([])->create();
        GymSubscription::start($this->gym, new SubscriptionTerms($plan));

        expect(packages()->isFinishing($feature))->toBeFalse();
    }
});

it('counts members whose membership is running, each once, and staff and branches that aren\'t archived', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->small));
    app(CurrentOrganization::class)->clear();
    $branch = Branch::factory()->for($this->gym)->create();
    $renewed = Member::factory()->for($branch, 'homeBranch')->create();
    Membership::factory()->for($this->gym)->for($renewed)->create(['starts_on' => '2026-11-01', 'ends_on' => '2026-12-01']);
    Membership::factory()->for($this->gym)->for($renewed)->create(['starts_on' => '2026-12-02', 'ends_on' => '2026-12-31']);
    $left = Member::factory()->for($branch, 'homeBranch')->create();
    Membership::factory()->for($this->gym)->for($left)->create(['starts_on' => '2026-10-01', 'ends_on' => '2026-11-30']);
    Member::factory()->for($branch, 'homeBranch')->create();
    Staff::factory()->for($this->gym)->create();
    Staff::factory()->for($this->gym)->create()->delete();
    app(CurrentOrganization::class)->set($this->gym);

    expect(packages()->countOf(Limit::Members))->toBe(1)
        ->and(packages()->roomFor(Limit::Members))->toBe(1)
        ->and(packages()->refusalToAdd(Limit::Members))->toBeNull()
        ->and(packages()->refusalToAdd(Limit::Members, 2)?->getMessage())->toBe('The gym\'s platform plan allows 2 members with a running membership. There is room for 1 more. An owner can ask for a bigger plan.')
        ->and(packages()->countOf(Limit::Staff))->toBe(Staff::query()->withTrashed()->count() - 1)
        ->and(packages()->countOf(Limit::Branches))->toBe(1)
        ->and(packages()->roomFor(Limit::Branches))->toBeNull();
});

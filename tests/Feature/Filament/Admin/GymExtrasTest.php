<?php

declare(strict_types=1);

use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Packages\Limit;
use App\Domains\PlatformBilling\ExtraTerms;
use App\Domains\PlatformBilling\Models\GymExtra;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use App\Filament\Admin\Resources\Gyms\Pages\ViewGym;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-12-10 10:00', 'Africa/Addis_Ababa'));
    $this->admin = actingAsPlatformAdminInPanel();
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'timezone' => 'Africa/Addis_Ababa']);
    $this->plan = PlatformPlan::factory()->including([Feature::Shop], [Limit::Members->value => 100])->create(['name' => 'Starter']);
    $this->page = fn () => Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()]);
    $this->button = fn (string $name): TestAction => TestAction::make($name)->schemaComponent('extras');
});

it('gives room for more members until a day, for a price', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->plan), firstBillingDay: CarbonImmutable::parse('2027-01-01'));

    ($this->page)()
        ->mountAction(($this->button)('giveExtra'))
        ->fillForm(['what' => 'limit:members', 'how_many' => 50, 'lasts' => 'date', 'ends_on' => '2026-12-20', 'price' => 'monthly', 'monthly_price' => '300'])
        ->assertMountedActionModalSee('so it is never charged')
        ->fillForm(['ends_on' => '2027-03-31', 'reason' => 'Growing fast.'])
        ->assertMountedActionModalSee('for the period from 1 Jan 2027')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Extra given. The owners are told.');

    $extra = GymExtra::query()->acrossOrganizations()->sole();
    expect($extra->limit)->toBe(Limit::Members)
        ->and($extra->how_many)->toBe(50)
        ->and($extra->ends_on?->toDateString())->toBe('2027-03-31')
        ->and($extra->monthly_price->toDecimal())->toBe('300.00')
        ->and($extra->given_by_user_id)->toBe($this->admin->id);

    ($this->page)()->assertSee(['Members: 50 more, until 31 Mar 2027', '300.00 ETB a month', 'Growing fast.', '0 of 150']);
});

it('gives a feature with no end, extends one and ends one', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->plan));
    ($this->page)()
        ->callAction(($this->button)('giveExtra'), ['what' => 'feature:classes', 'lasts' => 'no_end', 'price' => 'free', 'reason' => 'Promised.'])
        ->assertHasNoActionErrors();
    $classes = GymExtra::query()->acrossOrganizations()->sole();
    expect($classes->feature)->toBe(Feature::Classes)->and($classes->ends_on)->toBeNull()->and($classes->isFree())->toBeTrue();

    ($this->page)()->assertActionDoesNotExist(($this->button)('extendExtra'));
    $leads = GymExtra::give($this->gym, ExtraTerms::feature(Feature::Leads, CarbonImmutable::parse('2026-12-20')), 'A try.', $this->admin);
    ($this->page)()
        ->callAction(($this->button)('extendExtra'), ['extra' => $leads->id, 'lasts' => 'date', 'ends_on' => '2026-12-15'])
        ->assertNotified('Choose a day after its last day now, or no end.');
    ($this->page)()
        ->callAction(($this->button)('extendExtra'), ['extra' => $leads->id, 'lasts' => 'date', 'ends_on' => '2027-01-15'])
        ->assertHasNoActionErrors();
    ($this->page)()
        ->mountAction(($this->button)('endExtra'))
        ->fillForm(['extra' => $classes->id, 'reason' => 'They moved.'])
        ->assertMountedActionModalSee('At once.')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect($leads->refresh()->ends_on?->toDateString())->toBe('2027-01-15')
        ->and($classes->refresh()->ends_on?->toDateString())->toBe('2026-12-09');
});

it('offers nothing to give a gym that has everything', function () {
    ($this->page)()->assertActionDoesNotExist(($this->button)('giveExtra'));

    GymSubscription::start($this->gym, new SubscriptionTerms(PlatformPlan::factory()->create()));
    ($this->page)()->assertActionDoesNotExist(($this->button)('giveExtra'));
});

it('shows support admins what a gym has as an extra, without its price or a way to change it', function () {
    GymSubscription::start($this->gym, new SubscriptionTerms($this->plan));
    GymExtra::give($this->gym, ExtraTerms::feature(Feature::Classes, CarbonImmutable::parse('2026-12-20'), Money::of('300')), 'A secret deal.', $this->admin);
    actingAsPlatformAdminInPanel(PlatformRole::Support);

    ($this->page)()
        ->assertSee('Group classes, until 20 Dec 2026')
        ->assertDontSee(['300.00 ETB', 'A secret deal.'])
        ->assertActionDoesNotExist(($this->button)('giveExtra'))
        ->assertActionDoesNotExist(($this->button)('extendExtra'))
        ->assertActionDoesNotExist(($this->button)('endExtra'));
});

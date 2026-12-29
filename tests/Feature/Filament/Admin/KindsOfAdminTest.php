<?php

declare(strict_types=1);

use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Filament\Admin\AdminUser;
use App\Filament\Admin\Pages\Dashboard;
use App\Filament\Admin\Pages\GymUsePage;
use App\Filament\Admin\Pages\Health;
use App\Filament\Admin\Resources\Gyms\GymResource;
use App\Filament\Admin\Resources\Gyms\Pages\ListGyms;
use App\Filament\Admin\Resources\Gyms\Pages\ViewGym;
use App\Filament\Admin\Widgets\FailedJobs;
use App\Filament\Admin\Widgets\HealthOverview;
use App\Filament\Admin\Widgets\ScheduledJobs;
use App\Filament\Admin\Widgets\SmsByDayChart;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * What a support admin may open and do (ADR 0083). Everything else in the
 * admin panel is a full admin's: a new page, widget or action is refused
 * here until it is added to these lists on purpose.
 */
const PAGES_FOR_SUPPORT = [Dashboard::class, GymUsePage::class, Health::class];
const WIDGETS_FOR_SUPPORT = [HealthOverview::class, SmsByDayChart::class, ScheduledJobs::class, FailedJobs::class];
const RESOURCES_FOR_SUPPORT = [GymResource::class];
const GYM_ACTIONS_FOR_SUPPORT = ['support', 'resendInvite'];

beforeEach(function () {
    Notification::fake();
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->plan = PlatformPlan::factory()->create();
});

it('opens to support admins only what is listed, and everything to full ones', function () {
    $panel = Filament::getPanel('admin');
    $open = fn (array $classes, string $check): array => array_values(array_filter($classes, fn (string $class): bool => $class::$check()));

    actingAsPlatformAdminInPanel(PlatformRole::Support);
    expect($open($panel->getPages(), 'canAccess'))->toEqualCanonicalizing(PAGES_FOR_SUPPORT)
        ->and($open($panel->getResources(), 'canAccess'))->toEqualCanonicalizing(RESOURCES_FOR_SUPPORT)
        ->and($open($panel->getWidgets(), 'canView'))->toEqualCanonicalizing(WIDGETS_FOR_SUPPORT);

    actingAsPlatformAdminInPanel();
    expect($open($panel->getPages(), 'canAccess'))->toHaveCount(count($panel->getPages()))
        ->and($open($panel->getResources(), 'canAccess'))->toHaveCount(count($panel->getResources()))
        ->and($open($panel->getWidgets(), 'canView'))->toHaveCount(count($panel->getWidgets()));
});

it('refuses a support admin every other page by its address', function () {
    actingAsPlatformAdminInPanel(PlatformRole::Support);
    GymSubscription::start($this->gym, new SubscriptionTerms($this->plan));
    $invoice = GymInvoice::issueNext($this->gym);

    $this->get(GymResource::getUrl('index'))->assertOk();
    $this->get(GymResource::getUrl('view', ['record' => $this->gym]))->assertOk();
    $this->get(GymResource::getUrl('create'))->assertForbidden();
    $this->get(GymResource::getUrl('edit', ['record' => $this->gym]))->assertForbidden();
    $this->get(route('platform-bill.invoice', $invoice->getKey()))->assertForbidden();

    foreach (Filament::getPanel('admin')->getResources() as $resource) {
        if (! in_array($resource, RESOURCES_FOR_SUPPORT, true)) {
            $this->get($resource::getUrl('index'))->assertForbidden();
        }
    }
});

it('lets a support admin do only what is listed on a gym\'s page, in whatever state the gym is', function (Closure $given) {
    $full = User::factory()->create();
    $full->makePlatformAdmin();
    $given->call($this, $full);
    $this->owner->user->forceFill(['password' => null])->save();
    actingAsPlatformAdminInPanel(PlatformRole::Support);

    $page = Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->assertSee('What it has')
        ->assertDontSee('Changes apply from the next invoice.');

    foreach ($page->instance()->getCachedHeaderActions() as $action) {
        in_array($action->getName(), GYM_ACTIONS_FOR_SUPPORT, true)
            ? $page->assertActionVisible($action->getName())
            : $page->assertActionHidden($action->getName());
    }
})->with([
    'open and not billed' => [fn (User $full) => null],
    'on its trial' => [fn (User $full) => GymSubscription::start($this->gym, new SubscriptionTerms($this->plan), trialDays: 30)],
    'paused' => [fn (User $full) => $this->gym->suspend($full, 'Unpaid.')],
    'closed' => [fn (User $full) => $this->gym->close($full, 'Sold.')],
]);

it('does nothing when a support admin calls a full admin\'s action directly', function () {
    actingAsPlatformAdminInPanel(PlatformRole::Support);

    $page = Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()]);
    $page->call('mountAction', 'pause')->set('mountedActions.0.data.reason', 'Because')->call('callMountedAction');
    $page->call('mountAction', 'setUpBilling')->call('callMountedAction');

    expect($this->gym->refresh()->isSuspended())->toBeFalse()
        ->and(GymSubscription::of($this->gym))->toBeNull();
});

it('hides what gyms owe the platform from a support admin\'s list', function () {
    actingAsPlatformAdminInPanel(PlatformRole::Support);
    Livewire::test(ListGyms::class)
        ->assertCanSeeTableRecords([$this->gym])
        ->assertTableColumnHidden('owes')
        ->assertTableColumnHidden('bill')
        ->assertActionHidden('create');

    actingAsPlatformAdminInPanel();
    Livewire::test(ListGyms::class)->assertTableColumnVisible('owes')->assertActionVisible('create');
});

it('lets a support admin visit a gym and send its owner\'s invite again', function () {
    $this->owner->user->forceFill(['password' => null])->save();
    $support = actingAsPlatformAdminInPanel(PlatformRole::Support);

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->callAction('resendInvite')
        ->assertNotified('Invite sent by SMS.')
        ->callAction('support', ['reason' => 'Owner called.']);

    expect(SupportVisit::openFor($support, $this->gym))->not->toBeNull();
});

it('takes effect at once when a full admin becomes a support admin', function () {
    $admin = actingAsPlatformAdminInPanel();
    $page = Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])->assertActionVisible('pause');

    $admin->makePlatformAdmin(role: PlatformRole::Support);
    $this->actingAs(AdminUser::query()->findOrFail($admin->id), 'admin_panel');

    $page->call('$refresh')->assertActionHidden('pause');
});

it('treats an admin of no kind as a support admin', function () {
    $admin = User::factory()->create(['is_platform_admin' => true]);

    expect($admin->isFullPlatformAdmin())->toBeFalse();
});

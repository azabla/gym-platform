<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Models\SupportVisit;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Organizations\Tenancy\CurrentStaff;
use App\Domains\Organizations\Tenancy\CurrentSupportVisit;
use App\Filament\Admin\AdminUser;
use App\Filament\Admin\Resources\Gyms\Pages\ViewGym;
use App\Filament\Staff\Auth\Login as StaffLogin;
use App\Filament\Staff\Middleware\ReadOnlyDuringSupport;
use App\Filament\Staff\PanelUser;
use App\Filament\Staff\Resources\SupportVisits\Pages\ListSupportVisits;
use App\Filament\Staff\Support\SupportAccess;
use App\Notifications\SupportVisitStarted;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    Notification::fake();
    $this->gym = Organization::factory()->create(['name' => 'Demo Gym', 'slug' => 'demo-gym']);
    $this->owner = Staff::factory()->for($this->gym)->owner()->create();
    $this->admin = User::factory()->withAuthenticatorApp()->create(['name' => 'Selam Tadesse', 'phone' => '+251911000000', 'password' => 'secret-password']);
    $this->admin->makePlatformAdmin();

    /** Sign the admin in to the staff panel on an open visit, as Open support access does. */
    $this->visiting = function (): SupportVisit {
        $visit = SupportVisit::start($this->admin, $this->gym, 'Owner called.');
        $this->actingAs(PanelUser::query()->findOrFail($this->admin->id), 'staff_panel');

        return $visit;
    };
});

it('opens the gym\'s staff panel from the admin panel, with a reason the owners are told', function () {
    $this->actingAs(AdminUser::query()->findOrFail($this->admin->id), 'admin_panel');
    Filament::setCurrentPanel('admin');

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->callAction('support', ['reason' => 'Owner called: plans look wrong.'])
        ->assertRedirect(route('filament.staff.pages.dashboard', ['tenant' => 'demo-gym']));

    expect(SupportVisit::query()->acrossOrganizations()->sole()->reason)->toBe('Owner called: plans look wrong.');
    $this->assertAuthenticatedAs(PanelUser::query()->findOrFail($this->admin->id), 'staff_panel');
    Notification::assertSentTo($this->owner, SupportVisitStarted::class);

    Livewire::test(ViewGym::class, ['record' => $this->gym->getRouteKey()])
        ->assertSee('Owner called: plans look wrong. · open now');
});

it('shows the gym to a visiting admin as an owner sees it, with the banner, even while it is paused', function () {
    ($this->visiting)();
    $this->gym->suspend($this->admin, 'Unpaid.');

    $this->get('/staff/demo-gym')
        ->assertOk()
        ->assertSee('Support access to Demo Gym: you can look but not change anything')
        ->assertSee('End support access');
    $this->get('/staff/demo-gym/members')->assertOk();
    $this->get('/staff/demo-gym/support-visits')->assertOk()->assertSee('Owner called.');
});

it('refuses every change during a visit, while seeing stays allowed', function () {
    $visit = ($this->visiting)();
    app(CurrentOrganization::class)->set($this->gym);
    app(CurrentStaff::class)->set(SupportAccess::staffFor($this->admin, $this->gym));
    app(CurrentSupportVisit::class)->set($visit);
    $user = PanelUser::query()->findOrFail($this->admin->id);

    expect(Gate::forUser($user)->allows('viewAny', Member::class))->toBeTrue()
        ->and(Gate::forUser($user)->allows('create', Member::class))->toBeFalse()
        ->and(Gate::forUser($user)->allows('update', Member::factory()->for(Branch::factory()->for($this->gym), 'homeBranch')->create()))->toBeFalse();
});

it('makes the database refuse writes during a visit, even where a page forgot to ask', function () {
    $visit = SupportVisit::start($this->admin, $this->gym, 'Owner called.');
    app(CurrentSupportVisit::class)->set($visit);

    app(ReadOnlyDuringSupport::class)->handle(Request::create('/staff/demo-gym'), function (): Response {
        DB::table('support_visits')->update(['reason' => 'Changed']);

        return response('written');
    });
})->throws(QueryException::class, 'read-only transaction');

it('ends the visit from the banner, signs the admin out of the staff panel and sends them back to the gym', function () {
    $visit = ($this->visiting)();

    $this->post(route('support-access.end'))
        ->assertRedirect(route('filament.admin.resources.gyms.view', ['record' => $this->gym]));

    expect($visit->refresh()->isOpen())->toBeFalse();
    $this->assertGuest('staff_panel');
});

it('sends an admin whose visit ran out back to the admin panel', function () {
    ($this->visiting)();
    $this->travel(61)->minutes();

    $this->get('/staff/demo-gym')->assertRedirect(route('filament.admin.resources.gyms.view', ['record' => $this->gym]));
    $this->assertGuest('staff_panel');
});

it('opens only the gym the visit is to', function () {
    $other = Organization::factory()->create(['slug' => 'other-gym']);
    SupportVisit::start($this->admin, $other, 'Another call.');
    $this->actingAs(PanelUser::query()->findOrFail($this->admin->id), 'staff_panel');

    $this->get('/staff/demo-gym')->assertNotFound();
});

it('keeps an admin who never visited the gym out of it', function () {
    $this->actingAs(PanelUser::query()->findOrFail($this->admin->id), 'staff_panel');

    $this->get('/staff/demo-gym')->assertForbidden();
});

it('never signs an admin in to the staff panel with their password, even during a visit', function () {
    SupportVisit::start($this->admin, $this->gym, 'Owner called.');
    Filament::setCurrentPanel('staff');

    Livewire::test(StaffLogin::class)
        ->fillForm(['phone' => '0911 00 00 00', 'password' => 'secret-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['phone']);

    $this->assertGuest('staff_panel');
});

it('lists support visits for owners only', function () {
    SupportVisit::start($this->admin, $this->gym, 'Owner called.');

    actingAsStaffInPanel($this->gym, StaffRole::Owner);
    Livewire::test(ListSupportVisits::class)->assertOk()->assertSee(['Selam Tadesse', 'Owner called.', 'Open now']);

    actingAsStaffInPanel($this->gym, StaffRole::Manager);
    Livewire::test(ListSupportVisits::class)->assertForbidden();
});

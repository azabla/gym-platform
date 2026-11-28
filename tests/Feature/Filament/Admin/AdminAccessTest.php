<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Filament\Admin\AdminUser;
use App\Filament\Admin\Auth\Login as AdminLogin;
use App\Filament\Staff\Auth\Login as StaffLogin;
use App\Filament\Staff\PanelUser;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Crypt;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

/**
 * A platform admin, as the platform:admins command makes one.
 */
function platformAdmin(string $phone = '+251911000000'): User
{
    $admin = User::factory()->create(['name' => 'Selam Tadesse', 'phone' => $phone, 'password' => 'secret-password']);
    $admin->makePlatformAdmin();

    return $admin;
}

it('signs a platform admin in with their phone, password and a code from their authenticator app', function () {
    Filament::setCurrentPanel('admin');
    $admin = platformAdmin();
    $admin->forceFill(['app_authentication_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP')])->save();

    $login = Livewire::test(AdminLogin::class)
        ->fillForm(['phone' => '0911 00 00 00', 'password' => 'secret-password'])
        ->call('authenticate')
        ->assertNoRedirect();

    $this->assertGuest('admin_panel');

    $login->set('data.multiFactor.app.code', '000000')->call('authenticate')->assertHasErrors();
    $this->assertGuest('admin_panel');

    $login->set('data.multiFactor.app.code', app(Google2FA::class)->getCurrentOtp('JBSWY3DPEHPK3PXP'))
        ->call('authenticate')
        ->assertRedirect(route('filament.admin.pages.dashboard'));

    $this->assertAuthenticatedAs(AdminUser::query()->findOrFail($admin->id), 'admin_panel');
    $this->get(route('filament.admin.pages.dashboard'))->assertOk()->assertSee('Gym Platform admin');
    $this->get(route('filament.admin.auth.profile'))->assertOk()->assertSee('Authenticator app');
});

it('sends an admin without an authenticator app to set one up before anything else', function () {
    Filament::setCurrentPanel('admin');
    $admin = platformAdmin();
    $this->actingAs(AdminUser::query()->findOrFail($admin->id), 'admin_panel');

    $this->get(route('filament.admin.pages.dashboard'))
        ->assertRedirect(route('filament.admin.auth.multi-factor-authentication.set-up-required'));
    $this->get(route('filament.admin.auth.multi-factor-authentication.set-up-required'))->assertOk();
});

it('forgets the authenticator app of an admin who lost their phone, and only an admin\'s', function () {
    $admin = platformAdmin();
    $admin->forceFill(['app_authentication_secret' => Crypt::encryptString('JBSWY3DPEHPK3PXP'), 'app_authentication_recovery_codes' => Crypt::encryptString('[]')])->save();

    $this->artisan('platform:admins', ['action' => 'reset-2fa', '--phone' => '0911 00 00 00'])->assertSuccessful();
    $this->artisan('platform:admins', ['action' => 'reset-2fa', '--phone' => '0911 99 99 99'])->assertFailed();

    expect($admin->refresh()->app_authentication_secret)->toBeNull()
        ->and($admin->app_authentication_recovery_codes)->toBeNull();
});

it('keeps gym staff and everyone else out of the admin panel', function () {
    Filament::setCurrentPanel('admin');
    $owner = Staff::factory()->for(Organization::factory())->create();
    $owner->user->update(['phone' => '+251911223344', 'password' => 'secret-password']);

    Livewire::test(AdminLogin::class)
        ->fillForm(['phone' => '0911 22 33 44', 'password' => 'secret-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['phone']);

    $this->assertGuest('admin_panel');
    $this->get(route('filament.admin.pages.dashboard'))->assertRedirect(route('filament.admin.auth.login'));

    // Signed in to the staff panel is no way into the admin panel.
    $this->actingAs(PanelUser::query()->findOrFail($owner->user_id), 'staff_panel')
        ->get(route('filament.admin.pages.dashboard'))
        ->assertRedirect(route('filament.admin.auth.login'));
});

it('gives a platform admin who works at no gym no way into the staff panel', function () {
    Filament::setCurrentPanel('staff');
    platformAdmin('+251911000000');

    Livewire::test(StaffLogin::class)
        ->fillForm(['phone' => '0911 00 00 00', 'password' => 'secret-password'])
        ->call('authenticate')
        ->assertHasFormErrors(['phone']);

    $this->assertGuest('staff_panel');
});

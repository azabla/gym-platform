<?php

declare(strict_types=1);

use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\PasswordLink;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Notifications\PlatformAdminAddedNotification;
use App\Filament\Admin\AdminUser;
use App\Filament\Admin\Resources\Admins\AdminResource;
use App\Filament\Admin\Resources\Admins\Pages\ListAdmins;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

beforeEach(function () {
    Notification::fake();
    $this->admin = actingAsPlatformAdminInPanel();
    $this->code = fn (): string => app(Google2FA::class)->getCurrentOtp('JBSWY3DPEHPK3PXP');
    $this->abel = User::factory()->withAuthenticatorApp()->create(['name' => 'Abel Asrat']);
    $this->abel->makePlatformAdmin(role: PlatformRole::Support);
    $this->abelsRow = AdminUser::query()->findOrFail($this->abel->id);
});

it('lists the admins, and only them', function () {
    $owner = User::factory()->create(['name' => 'Not An Admin']);

    $this->get(AdminResource::getUrl())->assertOk()->assertSee(['Selam Tadesse', 'Abel Asrat', 'Support admin'])->assertDontSee('Not An Admin');
    Livewire::test(ListAdmins::class)
        ->filterTable('platform_role', 'support')
        ->assertCanSeeTableRecords([$this->abelsRow])
        ->assertCountTableRecords(1);
});

it('adds an admin by phone, who gets an SMS to set a password', function () {
    Livewire::test(ListAdmins::class)
        ->callAction('add', ['phone' => '0911 77 88 99', 'name' => 'Hana Girma', 'role' => 'support', 'own_code' => ($this->code)()])
        ->assertHasNoActionErrors()
        ->assertNotified('Admin added. They have an SMS to sign in.');

    $hana = User::query()->where('phone', '+251911778899')->sole();

    expect($hana->is_platform_admin)->toBeTrue()
        ->and($hana->platform_role)->toBe(PlatformRole::Support)
        ->and(PasswordLink::query()->where('user_id', $hana->id)->exists())->toBeTrue();
    Notification::assertSentTo($hana, PlatformAdminAddedNotification::class, fn (PlatformAdminAddedNotification $sms): bool => str_contains($sms->toSms($hana), '/password/'));
});

it('tells someone who has a password already where to sign in', function () {
    $owner = User::factory()->create(['phone' => '+251911778899', 'password' => 'secret-password']);

    Livewire::test(ListAdmins::class)
        ->callAction('add', ['phone' => '0911 77 88 99', 'name' => 'Someone', 'role' => 'full', 'own_code' => ($this->code)()]);

    Notification::assertSentTo($owner, PlatformAdminAddedNotification::class, fn (PlatformAdminAddedNotification $sms): bool => str_contains($sms->toSms($owner), route('filament.admin.auth.login')));
    expect($owner->refresh()->name)->not->toBe('Someone');
});

it('does nothing with a wrong code, a code used already or after too many tries', function () {
    $try = fn (string $code) => Livewire::test(ListAdmins::class)
        ->callAction(TestAction::make('changeRole')->table($this->abelsRow), ['role' => 'full', 'own_code' => $code]);

    $try('000000')->assertHasActionErrors(['own_code']);
    expect($this->abel->refresh()->platform_role)->toBe(PlatformRole::Support);

    $code = ($this->code)();
    $try($code)->assertHasNoActionErrors();
    expect($this->abel->refresh()->platform_role)->toBe(PlatformRole::Full);

    Livewire::test(ListAdmins::class)
        ->callAction(TestAction::make('remove')->table($this->abelsRow), ['own_code' => $code])
        ->assertHasActionErrors(['own_code']);
    expect($this->abel->refresh()->is_platform_admin)->toBeTrue();

    foreach (range(1, 5) as $ignored) {
        $try('000000');
    }

    $try(($this->code)())->assertHasActionErrors(['own_code' => 'Too many wrong codes. Try again in a minute.']);
});

it('resets a lost authenticator app and removes an admin', function () {
    Livewire::test(ListAdmins::class)
        ->callAction(TestAction::make('resetAuthenticator')->table($this->abelsRow), ['own_code' => ($this->code)()])
        ->assertHasNoActionErrors();
    expect($this->abel->refresh()->app_authentication_secret)->toBeNull();

    // The app's next code: each works once.
    $next = app(Google2FA::class)->oathTotp('JBSWY3DPEHPK3PXP', app(Google2FA::class)->getTimestamp() + 1);
    Livewire::test(ListAdmins::class)
        ->callAction(TestAction::make('remove')->table($this->abelsRow), ['own_code' => $next])
        ->assertHasNoActionErrors()
        ->assertNotified('Admin removed.');
    expect($this->abel->refresh()->is_platform_admin)->toBeFalse();
});

it('offers nobody a change to themselves', function (string $action) {
    Livewire::test(ListAdmins::class)
        ->assertActionHidden(TestAction::make($action)->table(AdminUser::query()->findOrFail($this->admin->id)));
})->with(['changeRole', 'resetAuthenticator', 'remove']);

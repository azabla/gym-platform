<?php

declare(strict_types=1);

use App\Domains\Identity\Enums\PlatformRole;
use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Exceptions\PlatformAdminRefused;
use App\Domains\Organizations\Platform\PlatformAdmins;
use App\Domains\Shared\PhoneNumber\PhoneNumber;

beforeEach(function () {
    $this->admin = User::factory()->create();
    $this->admin->makePlatformAdmin();
    $this->other = User::factory()->withAuthenticatorApp()->create();
    $this->other->makePlatformAdmin();
});

it('refuses someone who is an admin already', function () {
    expect(fn () => PlatformAdmins::add(PhoneNumber::of((string) User::factory()->create(['phone' => '+251911223344', 'is_platform_admin' => true])->phone), 'Abel', PlatformRole::Support, $this->admin))
        ->toThrow(PlatformAdminRefused::class, 'already a platform admin');
});

it('lets nobody change, remove or reset themselves', function (Closure $change) {
    expect(fn () => $change($this->admin))->toThrow(PlatformAdminRefused::class, 'Another full admin')
        ->and($this->admin->refresh()->isFullPlatformAdmin())->toBeTrue();
})->with([
    'kind' => [fn (User $admin) => PlatformAdmins::changeRole($admin, PlatformRole::Support, $admin)],
    'removed' => [fn (User $admin) => PlatformAdmins::remove($admin, $admin)],
    'authenticator' => [fn (User $admin) => PlatformAdmins::resetAuthenticator($admin, $admin)],
]);

it('refuses an admin who was removed meanwhile, so a full one always remains', function () {
    $staleOther = User::query()->findOrFail($this->other->id);
    PlatformAdmins::remove($this->other, $this->admin);

    expect(fn () => PlatformAdmins::remove($this->admin, $staleOther))->toThrow(PlatformAdminRefused::class)
        ->and($this->admin->refresh()->isFullPlatformAdmin())->toBeTrue()
        ->and($this->other->refresh()->is_platform_admin)->toBeFalse()
        ->and($this->other->platform_role)->toBeNull()
        ->and($this->other->app_authentication_secret)->toBeNull();
});

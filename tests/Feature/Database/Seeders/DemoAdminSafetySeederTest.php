<?php

declare(strict_types=1);

use App\Domains\Identity\Models\User;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\SupportVisit;
use Database\Seeders\DemoAdminSafetySeeder;
use Illuminate\Support\Facades\Notification;

it('adds a platform admin\'s support visit, a gym paused and resumed with its membership extended, and a closed gym, once', function () {
    Notification::fake();
    $this->seed();
    $this->seed(DemoAdminSafetySeeder::class);
    $this->seed(DemoAdminSafetySeeder::class);

    $adama = Organization::query()->where('slug', 'adama-fitness')->sole();
    $membership = Membership::query()->acrossOrganizations()->where('organization_id', $adama->id)->sole();

    expect(User::query()->where('phone', '+251911000091')->sole()->is_platform_admin)->toBeTrue()
        ->and(SupportVisit::query()->acrossOrganizations()->sole()->isOpen())->toBeFalse()
        ->and($adama->isSuspended())->toBeFalse()
        ->and((int) $membership->starts_on->diffInDays($membership->ends_on))->toBeGreaterThan(35)
        ->and(Organization::query()->where('slug', 'merkato-fitness')->sole()->isClosed())->toBeTrue();
});

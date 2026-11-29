<?php

declare(strict_types=1);

use App\Domains\Activity\Enums\ActivityAction;
use App\Domains\Activity\Models\ActivityRecord;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Models\Organization;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoMemberDataSeeder;
use Illuminate\Support\Facades\Notification;

it('logs a copy of a member\'s data and asks for one member to be erased, once', function () {
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoMemberDataSeeder::class);
    $this->seed(DemoMemberDataSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    expect(Member::query()->withTrashed()->whereNotNull('erase_requested_at')->count())->toBe(1)
        ->and(ActivityRecord::query()->where('action', ActivityAction::MemberDataCopied)->count())->toBe(1);
});

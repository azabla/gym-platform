<?php

declare(strict_types=1);

use App\Domains\Classes\Models\ClassPass;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoClassesSeeder;
use Database\Seeders\DemoClassPassesSeeder;
use Database\Seeders\DemoPackRemindersSeeder;
use Illuminate\Support\Facades\Notification;

it('sells Tigist 10 classes at Demo Gym once, ending in 3 days, so the reminders have a pass ending soon', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoClassesSeeder::class);
    $this->seed(DemoClassPassesSeeder::class);
    $this->seed(DemoPackRemindersSeeder::class);
    $this->seed(DemoPackRemindersSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    $pass = ClassPass::query()->withClassCounts()->whereHas('member', fn ($query) => $query->where('phone', '+251922345678'))->sole();
    expect($pass->typeName())->toBe('10 classes')
        ->and($pass->ends_on->toDateString())->toBe('2026-12-04')
        ->and($pass->classesLeftToBook())->toBe(10);
});

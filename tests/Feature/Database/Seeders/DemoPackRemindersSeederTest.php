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

it('sells Tigist a Yoga drop-in at Demo Gym once, so the reminders have a pass with one class left', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Africa/Addis_Ababa'));
    Notification::fake();
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoClassesSeeder::class);
    $this->seed(DemoClassPassesSeeder::class);
    $this->seed(DemoPackRemindersSeeder::class);
    $this->seed(DemoPackRemindersSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    $dropIn = ClassPass::query()->withClassCounts()->whereHas('member', fn ($query) => $query->where('phone', '+251922345678'))->sole();
    expect($dropIn->typeName())->toBe('Yoga drop-in')
        ->and($dropIn->classesLeftToBook())->toBe(1);
});

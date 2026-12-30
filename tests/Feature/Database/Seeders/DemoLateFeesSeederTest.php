<?php

declare(strict_types=1);

use App\Domains\Billing\Enums\MissedFeeKind;
use App\Domains\Billing\Models\Invoice;
use App\Domains\Billing\Models\MissedFee;
use App\Domains\Organizations\Models\BranchRules;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoClassesSeeder;
use Database\Seeders\DemoLateFeesSeeder;
use Illuminate\Support\Facades\Notification;

it('sets fees and charges one member for cancelling late and one for not coming, once, telling nobody', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoClassesSeeder::class);
    Notification::fake();
    $this->seed(DemoLateFeesSeeder::class);
    $this->seed(DemoLateFeesSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    expect(MissedFee::query()->orderBy('id')->get()->map(fn (MissedFee $fee): array => [$fee->kind, $fee->amount->toDecimal()])->all())
        ->toBe([[MissedFeeKind::LateCancel, '100.00'], [MissedFeeKind::NoShow, '150.00']])
        ->and(Invoice::query()->whereNull('issued_by_staff_id')->count())->toBe(2)
        ->and(BranchRules::query()->sole()->class_cancel_hours)->toBe(1);
    Notification::assertNothingSent();
});

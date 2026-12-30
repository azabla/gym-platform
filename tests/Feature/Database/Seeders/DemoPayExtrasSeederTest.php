<?php

declare(strict_types=1);

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\PayAccountStatus;
use App\Domains\Payroll\Models\BankFile;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayAccount;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Payroll\Sheets\PaySheets;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoPayExtrasSeeder;
use Database\Seeders\DemoPaySeeder;
use Database\Seeders\DemoShiftsSeeder;
use Database\Seeders\DemoTrainingSeeder;
use Illuminate\Support\Facades\Notification;

it('gives amounts that repeat and bank accounts, once, telling nobody, and leaves a file to make', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-25 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    $this->seed(DemoTrainingSeeder::class);
    $this->seed(DemoShiftsSeeder::class);
    $this->seed(DemoPaySeeder::class);
    Notification::fake();
    $this->seed(DemoPayExtrasSeeder::class);
    $this->seed(DemoPayExtrasSeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    expect(RepeatingAmount::query()->count())->toBe(2)
        ->and(PayAccount::query()->where('status', PayAccountStatus::InUse)->count())->toBe(3)
        ->and(PayAccount::query()->where('status', PayAccountStatus::Waiting)->count())->toBe(1);
    Notification::assertNothingSent();

    $person = fn (string $email): Staff => Staff::query()->whereRelation('user', 'email', $email)->sole();
    [$owner, $abebe] = [$person('owner@demo-gym.test'), $person('trainer1@demo-gym.test')];
    $month = CarbonImmutable::parse('2026-11-01');
    $net = app(PaySheets::class)->for($abebe, $month, CarbonImmutable::now())->net();
    MonthPay::approve($abebe, $month, $net, true, $owner);
    expect(BankFile::makeAll($gym, $month, $owner))->toHaveCount(1);
});

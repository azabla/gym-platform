<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Expense;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Payroll\Enums\MonthPayStatus;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\Sheets\PaySheet;
use App\Domains\Payroll\Sheets\PaySheets;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoPaySeeder;
use Database\Seeders\DemoShiftsSeeder;
use Database\Seeders\DemoTrainingSeeder;
use Illuminate\Support\Facades\Notification;

it('gives last month\'s pay, one person paid, one waiting and one to prepare, once, telling nobody', function (string $today) {
    $this->travelTo(CarbonImmutable::parse($today, 'Africa/Addis_Ababa'));
    $this->seed();
    $this->seed(DemoTrainingSeeder::class);
    $this->seed(DemoShiftsSeeder::class);
    Notification::fake();
    $this->seed(DemoPaySeeder::class);
    $this->seed(DemoPaySeeder::class);

    $gym = actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());
    $sheetOf = fn (string $email): PaySheet => app(PaySheets::class)->for(Staff::query()->whereRelation('user', 'email', $email)->sole(), $gym->today()->startOfMonth()->subMonth(), CarbonImmutable::now());
    [$desk, $marta, $abebe] = [$sheetOf('frontdesk@demo-gym.test'), $sheetOf('marta@demo-gym.test'), $sheetOf('trainer1@demo-gym.test')];

    expect(PayTerms::query()->count())->toBe(3)
        ->and(SalaryAdvance::query()->count())->toBe(1)
        ->and(Expense::query()->whereNotNull('staff_pay_kind')->count())->toBe(2)
        ->and([$desk->status, $marta->status, $abebe->status])->toBe([MonthPayStatus::Preparing, MonthPayStatus::Paid, MonthPayStatus::Waiting])
        ->and($desk->suggestionOf(PayLineKind::Late)?->details['times'])->toBeGreaterThanOrEqual(2)
        ->and($desk->suggestionOf(PayLineKind::Advance)?->amount->format())->toBe('-1,000.00 ETB')
        ->and(array_map(fn ($line) => $line->kind, $marta->lines))->toContain(PayLineKind::Missed)
        ->and(MonthPay::query()->whereNotNull('paid_at')->count())->toBe(1);
    Notification::assertNothingSent();
})->with(['mid-month' => '2026-12-25 10:00', 'on the 1st, with the last shifts in the month before' => '2026-12-01 10:00']);

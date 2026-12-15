<?php

declare(strict_types=1);

use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoActivitySeeder;
use Database\Seeders\DemoExpenseSeeder;
use Illuminate\Support\Facades\Notification;

it('records two months of expenses with rent and salaries repeating, and adds nothing when run again', function () {
    Notification::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-28 10:00', 'Africa/Addis_Ababa'));
    $this->seed();
    $this->seed(DemoActivitySeeder::class);
    $this->seed(DemoExpenseSeeder::class);
    $this->seed(DemoExpenseSeeder::class);

    actingAsOrganization(Organization::query()->where('slug', 'demo-gym')->sole());

    // Catching up at most 2 months: rent on 1 October and 1 November, two salaries on 28 September, October and November.
    expect(RepeatingExpense::query()->running()->count())->toBe(3)
        ->and(Expense::query()->whereNotNull('repeating_expense_id')->count())->toBe(8)
        ->and(Expense::query()->whereNull('repeating_expense_id')->count())->toBe(10)
        ->and(Expense::query()->where('from_drawer', true)->count())->toBe(1)
        ->and(Branch::query()->where('code', 'MAIN')->sole()->cashFloat()->format())->toBe('500.00 ETB')
        ->and(Expense::query()->whereNotNull('voided_at')->count())->toBe(1)
        ->and(Expense::query()->whereNull('branch_id')->count())->toBeGreaterThan(0);
});

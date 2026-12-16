<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\DefaultExpenseCategory;
use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\Expense;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Billing\Models\RepeatingExpense;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Two months of Demo Gym's expenses (ADR 0047), so profit has something to
 * show: rent for the whole gym and salaries at each branch repeat monthly
 * and are recorded for the months gone by, plus one-off expenses at both
 * branches by the owner and the Bole manager, one of them voided. Main's
 * opening float is 500 ETB, and the owner pays 200 ETB of cleaning
 * supplies from the drawer there (ADR 0067), and the receptionist pays
 * 150 ETB for water from theirs (ADR 0068). Run it
 * after DemoActivitySeeder, as `make demo` does; it adds nothing the second
 * time. Before 06:00 gym time the repeating ones wait for the hourly job.
 */
class DemoExpenseSeeder extends Seeder
{
    /**
     * [category, amount, days ago, method, branch code (null for the whole gym), payee, by the manager]
     *
     * @var list<array{0: DefaultExpenseCategory, 1: string, 2: int, 3: PaymentMethod, 4: string|null, 5: string|null, 6: bool}>
     */
    private const ONE_OFFS = [
        [DefaultExpenseCategory::Utilities, '3,200', 50, PaymentMethod::Telebirr, null, 'Ethiopian Electric Utility', false],
        [DefaultExpenseCategory::Equipment, '18,500', 42, PaymentMethod::BankTransfer, 'MAIN', 'Addis Fitness Supply', false],
        [DefaultExpenseCategory::Cleaning, '1,200', 35, PaymentMethod::Cash, 'BOLE', null, true],
        [DefaultExpenseCategory::Marketing, '4,000', 28, PaymentMethod::CbeBirr, null, 'Radio advert', false],
        [DefaultExpenseCategory::Utilities, '3,450', 20, PaymentMethod::Telebirr, null, 'Ethiopian Electric Utility', false],
        [DefaultExpenseCategory::Maintenance, '2,600', 12, PaymentMethod::Cash, 'BOLE', 'Treadmill repair', true],
        [DefaultExpenseCategory::Cleaning, '1,150', 5, PaymentMethod::Cash, 'BOLE', null, true],
        [DefaultExpenseCategory::Taxes, '900', 3, PaymentMethod::BankTransfer, null, 'Trade licence renewal', false],
    ];

    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): void {
            if (Expense::query()->exists() || RepeatingExpense::query()->exists()) {
                $this->command?->info('The demo expenses are already there.');

                return;
            }

            ExpenseCategory::startListFor($gym);

            $today = $gym->today();
            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $manager = $gym->staff()->where('role', StaffRole::Manager)->first();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();
            $bole = $gym->branches()->where('code', 'BOLE')->firstOrFail();
            $firstOfTwoMonthsAgo = $today->subMonthsNoOverflow(2)->startOfMonth();

            RepeatingExpense::start($owner, self::category(DefaultExpenseCategory::Rent), Money::of('25,000'), PaymentMethod::BankTransfer, null, 1, $firstOfTwoMonthsAgo, payee: 'Bole Medhanialem Building');
            RepeatingExpense::start($owner, self::category(DefaultExpenseCategory::Salaries), Money::of('12,000'), PaymentMethod::BankTransfer, $main, 28, $firstOfTwoMonthsAgo, note: 'Trainers and front desk at Main');
            RepeatingExpense::start($owner, self::category(DefaultExpenseCategory::Salaries), Money::of('8,000'), PaymentMethod::BankTransfer, $bole, 28, $firstOfTwoMonthsAgo, note: 'Trainers and front desk at Bole');
            $repeatingRecorded = RepeatingExpense::recordDue($gym);

            foreach (self::ONE_OFFS as [$category, $amount, $daysAgo, $method, $branchCode, $payee, $byTheManager]) {
                $branch = match ($branchCode) {
                    'MAIN' => $main,
                    'BOLE' => $bole,
                    default => null,
                };
                $by = $byTheManager && $manager !== null ? $manager : $owner;

                Expense::record($by, self::category($category), Money::of($amount), $today->subDays($daysAgo), $method, $branch, $payee);
            }

            self::recordAndVoidAMistake($owner, $main, $today);

            // The opening float and cash paid out of the drawer (ADR 0067).
            $main->setCashFloat(Money::of('500'));
            Expense::record($owner, self::category(DefaultExpenseCategory::Cleaning), Money::of('200'), $today, PaymentMethod::Cash, $main, 'Shola market', note: 'Mops and detergent', fromDrawer: true);

            // The receptionist pays for water from their own drawer (ADR 0068).
            $receptionist = $gym->staff()->where('role', StaffRole::Receptionist)->first();

            if ($receptionist !== null) {
                Expense::record($receptionist, self::category(DefaultExpenseCategory::Other), Money::of('150'), $today, PaymentMethod::Cash, $main, 'Water delivery', fromDrawer: true);
            }

            $this->command?->info("Recorded Demo Gym's expenses: rent and salaries repeating ({$repeatingRecorded} months recorded), ".count(self::ONE_OFFS).' one-off expenses and one voided.');
        });
    }

    private static function category(DefaultExpenseCategory $key): ExpenseCategory
    {
        return ExpenseCategory::query()->where('default_key', $key)->firstOrFail();
    }

    private static function recordAndVoidAMistake(Staff $owner, Branch $main, CarbonImmutable $today): void
    {
        Expense::record($owner, self::category(DefaultExpenseCategory::Equipment), Money::of('18,500'), $today->subDays(41), PaymentMethod::BankTransfer, $main, 'Addis Fitness Supply')
            ->void($owner, 'Recorded twice: the same invoice as the day before.');
    }
}

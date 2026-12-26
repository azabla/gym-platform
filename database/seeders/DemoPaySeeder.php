<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Models\ExpenseCategory;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Enums\PayBasis;
use App\Domains\Payroll\Events\AdvanceGiven;
use App\Domains\Payroll\Events\PaySentForApproval;
use App\Domains\Payroll\Events\StaffPaid;
use App\Domains\Payroll\Models\MonthPay;
use App\Domains\Payroll\Models\PayTerms;
use App\Domains\Payroll\Models\SalaryAdvance;
use App\Domains\Payroll\PaidHow;
use App\Domains\Payroll\Sheets\PaySheets;
use App\Domains\Shared\Money\Money;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Last month's staff pay at Demo Gym (ADR 0080), with the shifts behind it:
 * the receptionist, late three times and with an advance, still to prepare;
 * Abebe, on a salary with his sessions on top, waiting for the owner; and
 * Marta, who missed a shift, paid on the 1st. Selam and the manager have no
 * pay set. Run it after DemoShiftsSeeder and DemoTrainingSeeder, as `make
 * demo` does; it adds nothing the second time, and tells nobody.
 */
class DemoPaySeeder extends Seeder
{
    /** The working days of the month the receptionist came late, and how late they came. */
    private const LATE_ON = [3 => '06:40', 9 => '06:25', 17 => '07:10'];

    /** The working day of the month Marta didn't come. */
    private const MISSED_ON = 11;

    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (PayTerms::query()->exists()) {
                $this->command?->info('Demo Gym already pays its staff.');

                return false;
            }

            $person = fn (string $email): Staff => Staff::query()->whereRelation('user', 'email', $email)->firstOrFail();
            [$owner, $accountant] = [$person('owner@demo-gym.test'), $person('accounts@demo-gym.test')];
            [$desk, $marta, $abebe] = [$person('frontdesk@demo-gym.test'), $person('marta@demo-gym.test'), $person('trainer1@demo-gym.test')];
            $thisMonth = $gym->today()->startOfMonth();
            $month = $thisMonth->subMonth();

            $this->workTheMonth($gym, $desk, $marta, $month);
            ExpenseCategory::startListFor($gym);

            foreach ([[$desk, '8,000'], [$marta, '7,000'], [$abebe, '5,000']] as [$staff, $salary]) {
                PayTerms::setFor($staff, PayBasis::Monthly, Money::of($salary), $month, true, true, $owner);
            }

            SalaryAdvance::give($desk, Money::of('2,000'), 2, PaidHow::of($gym, $month->addDays(14), PaymentMethod::Cash), $owner, 'School fees');
            MonthPay::send($abebe, $month, $accountant);

            MonthPay::acceptAll($marta, $month, $accountant);
            $net = app(PaySheets::class)->for($marta, $month, CarbonImmutable::now())?->net() ?? Money::zero();
            MonthPay::approve($marta, $month, $net, false, $owner)
                ->markPaid(PaidHow::of($gym, $thisMonth, PaymentMethod::BankTransfer, 'FT26335MARTA'), $accountant);

            $this->command?->info('Last month\'s staff pay: Marta Haile is paid, Abebe Kebede waits for the owner, and the receptionist is still to prepare.');

            return true;
        }), [PaySentForApproval::class, StaffPaid::class, AdvanceGiven::class]);
    }

    /**
     * The shifts and clock-ins of the month, but for the days DemoShiftsSeeder
     * made. The screen showed the code all along, or nobody could be late.
     */
    private function workTheMonth(Organization $gym, Staff $desk, Staff $marta, CarbonImmutable $month): void
    {
        $main = Branch::query()->where('code', 'MAIN')->firstOrFail();
        $at = fn (CarbonImmutable $day, string $time): CarbonImmutable => CarbonImmutable::parse("{$day->toDateString()} {$time}", $gym->timezone)->utc();
        ClockInScreen::query()->orderBy('id')->firstOrFail()->forceFill(['created_at' => $at($month, '00:00')])->save();
        $workingDay = 0;

        for ($day = $month; $day->lessThan($month->addMonth()); $day = $day->addDay()) {
            if ($day->isSunday()) {
                continue;
            }

            $workingDay++;

            if (Shift::query()->whereIn('staff_id', [$desk->id, $marta->id])->where('day', $day->toDateString())->exists()) {
                continue;
            }

            DemoShiftsSeeder::shift($gym, $desk, $main, $day, '06:00', '14:00');
            DemoShiftsSeeder::clockIn($desk, $main, $at($day, self::LATE_ON[$workingDay] ?? '05:58'), $at($day, '14:02'));
            DemoShiftsSeeder::shift($gym, $marta, $main, $day, '14:00', '21:00');

            if ($workingDay !== self::MISSED_ON) {
                DemoShiftsSeeder::clockIn($marta, $main, $at($day, '13:56'), $at($day, '21:00'));
            }
        }
    }
}

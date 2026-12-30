<?php

namespace Database\Seeders;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Payroll\Enums\Bank;
use App\Domains\Payroll\Enums\PayLineKind;
use App\Domains\Payroll\Events\PayAccountChanged;
use App\Domains\Payroll\Models\PayAccount;
use App\Domains\Payroll\Models\RepeatingAmount;
use App\Domains\Shared\Money\Money;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * What repeats in staff pay at Demo Gym, and the accounts it goes to (ADR
 * 0086): the receptionist's transport allowance, untaxed, and a uniform taken
 * off for three months; accounts in use for the receptionist, Abebe and
 * Marta, and a new one of Marta's waiting for the owner. Files are left to
 * make, once pay is approved. Run it after DemoPaySeeder, as `make demo`
 * does; it adds nothing the second time, and tells nobody.
 */
class DemoPayExtrasSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (RepeatingAmount::query()->exists() || PayAccount::query()->exists()) {
                $this->command?->info('Demo Gym already has repeating amounts or bank accounts in its staff pay.');

                return false;
            }

            $person = fn (string $email): Staff => Staff::query()->whereRelation('user', 'email', $email)->firstOrFail();
            [$owner, $desk] = [$person('owner@demo-gym.test'), $person('frontdesk@demo-gym.test')];
            [$marta, $abebe] = [$person('marta@demo-gym.test'), $person('trainer1@demo-gym.test')];
            $lastMonth = $gym->today()->startOfMonth()->subMonth();

            RepeatingAmount::start($desk, PayLineKind::Allowance, 'Transport', Money::of('600'), Money::of('600'), $lastMonth, null, $owner);
            RepeatingAmount::start($desk, PayLineKind::RepeatingDeduction, 'Uniform', Money::of('200'), Money::zero(), $lastMonth, $lastMonth->addMonths(2), $owner);

            foreach ([[$desk, Bank::Cbe, '1000123456789'], [$abebe, Bank::Awash, '0132045678900'], [$marta, Bank::Cbe, '1000987654321']] as [$staff, $bank, $number]) {
                PayAccount::enter($staff, $bank, null, (string) $staff->user->name, $number, $owner);
            }

            PayAccount::enter($marta, Bank::Dashen, null, (string) $marta->user->name, '5012345678901', $marta);
            $this->command?->info('Staff pay: a transport allowance and a uniform for the receptionist, three bank accounts, and a new one of Marta Haile\'s to confirm.');

            return true;
        }), [PayAccountChanged::class]);
    }
}

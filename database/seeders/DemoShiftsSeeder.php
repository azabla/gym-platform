<?php

namespace Database\Seeders;

use App\Domains\Identity\Models\User;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Events\DaysChanged;
use App\Domains\Shifts\Events\WeekSet;
use App\Domains\Shifts\Models\ClockIn;
use App\Domains\Shifts\Models\ClockInScreen;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\StaffHour;
use App\Domains\Shifts\Rota;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Shifts at Demo Gym (ADR 0079): the receptionist works mornings and Marta
 * afternoons at Main, Monday to Saturday. On their last five days the
 * receptionist was late once and forgot to clock out once, and Marta missed a
 * shift and came in one morning extra. The screen they clocked in with is
 * gone since, so nobody is called late until someone shows the code again.
 * `make demo` runs it last; it adds nothing the second time, and tells nobody.
 */
class DemoShiftsSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (StaffHour::query()->exists()) {
                $this->command?->info('Demo Gym already has a rota.');

                return false;
            }

            $now = CarbonImmutable::now();
            $main = Branch::query()->where('name', 'Main Branch')->firstOrFail();
            $owner = Staff::query()->whereRelation('user', 'email', 'owner@demo-gym.test')->firstOrFail();
            $desk = Staff::query()->whereRelation('user', 'email', 'frontdesk@demo-gym.test')->firstOrFail();
            $marta = $this->marta($gym, $main);
            // The last five days they work, the latest first.
            $days = collect(range(1, 6))->map(fn (int $back): CarbonImmutable => $gym->today()->subDays($back))
                ->reject(fn (CarbonImmutable $day): bool => $day->isSunday())->take(5)->values()->all();
            $at = fn (CarbonImmutable $day, string $time): CarbonImmutable => CarbonImmutable::parse("{$day->toDateString()} {$time}", $gym->timezone)->utc();

            [$screen] = ClockInScreen::setUp($main, 'Front desk tablet', $owner);
            $screen->forceFill([
                'created_at' => $at($days[4], '00:00'),
                'last_seen_at' => $at($days[0], '21:00'),
                'removed_at' => $at($gym->today(), '00:00'),
            ])->save();

            foreach ($days as $index => $day) {
                self::shift($gym, $desk, $main, $day, '06:00', '14:00');
                $clockIn = self::clockIn($desk, $main, $at($day, $index === 1 ? '06:25' : '05:57'), $at($day, $index === 3 ? '14:00' : '14:03'));

                if ($index === 3) {
                    $clockIn->closeForThem($at($day, '14:00'), $at($day, '16:00'));
                }

                self::shift($gym, $marta, $main, $day, '14:00', '21:00');

                if ($index !== 2) {
                    self::clockIn($marta, $main, $at($day, '13:55'), $at($day, '21:01'));
                }
            }

            self::clockIn($marta, $main, $at($days[0], '08:00'), $at($days[0], '10:30'));

            foreach ([[$desk, '06:00', '14:00'], [$marta, '14:00', '21:00']] as [$staff, $from, $until]) {
                StaffHour::setFor($staff, array_map(fn (int $weekday): array => ['weekday' => $weekday, 'branch_id' => $main->id, 'starts_at' => $from, 'ends_at' => $until], range(1, 6)), $owner, $now);
            }

            // The trainers' shifts are their Trainer hours.
            Staff::query()->where('role', StaffRole::Trainer)->get()->each(fn (Staff $trainer): int => Rota::make($trainer, $now));

            $this->command?->info('The receptionist and Marta Haile have a rota, with a late day, a missed one and a forgotten clock-out to check.');

            return true;
        }), [WeekSet::class, DaysChanged::class]);
    }

    private function marta(Organization $gym, Branch $main): Staff
    {
        $user = User::query()->firstOrCreate(
            ['email' => 'marta@demo-gym.test'],
            ['name' => 'Marta Haile', 'phone' => '+251911000008', 'password' => 'password'],
        );
        $marta = $gym->staff()->firstOrCreate(['user_id' => $user->id], ['role' => StaffRole::Receptionist]);
        $marta->assignToBranches($main);

        return $marta;
    }

    /**
     * A shift gone by: the rota only makes those to come.
     */
    public static function shift(Organization $gym, Staff $staff, Branch $branch, CarbonImmutable $day, string $from, string $until): void
    {
        [$startsAt, $endsAt] = Rota::moments($day, $from, $until, $gym->timezone);

        (new Shift)->forceFill([
            'organization_id' => $gym->id,
            'staff_id' => $staff->id,
            'branch_id' => $branch->id,
            'day' => $day->toDateString(),
            'starts_at' => $startsAt->utc(),
            'ends_at' => $endsAt->utc(),
        ])->save();
    }

    public static function clockIn(Staff $staff, Branch $branch, CarbonImmutable $inAt, CarbonImmutable $outAt): ClockIn
    {
        $clockIn = new ClockIn;
        $clockIn->forceFill([
            'organization_id' => $staff->organization_id,
            'staff_id' => $staff->id,
            'branch_id' => $branch->id,
            'clocked_in_at' => $inAt,
            'clocked_out_at' => $outAt,
        ])->save();

        return $clockIn;
    }
}

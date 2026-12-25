<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use App\Domains\Training\Enums\TrainerRateKind;
use App\Domains\Training\Events\TrainingBoughtInApp;
use App\Domains\Training\Events\TrainingSessionAsked;
use App\Domains\Training\Events\TrainingSessionBooked;
use App\Domains\Training\Events\TrainingSessionCancelled;
use App\Domains\Training\Models\TrainerHour;
use App\Domains\Training\Models\TrainerRate;
use App\Domains\Training\Models\TrainerTimeOff;
use App\Domains\Training\Models\TrainingPack;
use App\Domains\Training\Models\TrainingPackage;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Personal training at Demo Gym (ADR 0052): two trainers with their pay,
 * two packages, and three members' training sold three weeks ago, paid in
 * full or in part, with sessions done and missed, some booked and one asked
 * for in the app. Run it after the base seed, as `make demo` does; it adds
 * nothing the second time, and tells no member.
 */
class DemoTrainingSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (TrainingPackage::query()->withTrashed()->exists()) {
                $this->command?->info('Demo Gym already sells personal training.');

                return in_array(true, [$this->boughtInTheApp($gym), $this->workingHours($gym)], true);
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();
            $abebe = $this->trainer($gym, 'trainer1@demo-gym.test', 'Abebe Kebede', '+251911000006');
            $abebe->assignToBranches($main);
            $selam = $this->trainer($gym, 'trainer2@demo-gym.test', 'Selam Tesfaye', '+251911000007');
            TrainerRate::setFor($abebe, TrainerRateKind::Percent, 40, $owner);
            TrainerRate::setFor($selam, TrainerRateKind::PerSession, Money::of('250'), $owner);

            $ten = new TrainingPackage(['name' => '10 sessions', 'description' => 'One-to-one with a trainer, within two months.', 'sessions_count' => 10, 'valid_days' => 60, 'price' => Money::of('6,000')]);
            $ten->save();
            $five = new TrainingPackage(['name' => '5 sessions', 'description' => 'A month of weekly sessions.', 'sessions_count' => 5, 'valid_days' => 30, 'price' => Money::of('3,250')]);
            $five->save();

            $today = $gym->today();
            $startsOn = $today->subDays(21);
            $members = Member::query()->whereNull('erased_at')->orderBy('id')->limit(3)->get();
            $now = CarbonImmutable::now();

            foreach ($members->values() as $index => $member) {
                [$package, $trainer, $paid] = [[$ten, $abebe, '6,000'], [$five, $selam, '3,250'], [$ten, $selam, '3,000']][$index];
                $pack = $this->soldOn($member, $package, $trainer, $main->id, $startsOn, $owner);
                Payment::receive($pack, Money::of($paid), PaymentMethod::Cash, null, $main, $startsOn, $owner);

                // A session a week since it started, at 07:00 where the gym is: the second missed.
                for ($week = 0; $week < 3; $week++) {
                    $session = $pack->book(CarbonImmutable::parse(self::openDaysAfter($startsOn->addWeeks($week), 1)->toDateString().' 07:00', $gym->timezone), 60, $owner, $now);
                    $week === 1 ? $session->markNoShow($trainer, $now) : $session->markDone($trainer, $now);
                }

                $pack->book(CarbonImmutable::parse(self::openDaysAfter($today, 2 + $index)->toDateString().' 18:00', $gym->timezone), 60, $owner, $now);
            }

            $pack = TrainingPack::query()->where('member_id', $members->first()?->id)->firstOrFail();
            $pack->book(CarbonImmutable::parse(self::openDaysAfter($today, 6)->toDateString().' 07:00', $gym->timezone), 60, null, $now);

            $this->command?->info('Demo Gym sells personal training: 2 trainers, 2 packages and 3 members\' training.');

            return in_array(true, [$this->boughtInTheApp($gym), $this->workingHours($gym)], true);
        }), [PaymentRecorded::class, TrainingSessionBooked::class, TrainingSessionAsked::class, TrainingBoughtInApp::class, TrainingSessionCancelled::class]);
    }

    /**
     * The trainers' weeks (ADR 0054): Abebe at Main, Monday to Saturday
     * mornings; Selam at Main on weekday evenings and at Bole on Saturday
     * mornings, with a day off ten days ahead. Once.
     */
    private function workingHours(Organization $gym): bool
    {
        $abebe = $gym->staff()->whereRelation('user', 'email', 'trainer1@demo-gym.test')->first();
        $selam = $gym->staff()->whereRelation('user', 'email', 'trainer2@demo-gym.test')->first();
        $main = $gym->branches()->where('code', 'MAIN')->first();
        $bole = $gym->branches()->where('code', 'BOLE')->first();

        if ($abebe === null || $selam === null || $main === null || $bole === null || TrainerHour::query()->exists()) {
            return false;
        }

        TrainerHour::setFor($abebe, array_map(fn (int $weekday): array => ['weekday' => $weekday, 'branch_id' => $main->id, 'starts_at' => '06:00', 'ends_at' => '12:00'], range(1, 6)));
        TrainerHour::setFor($selam, [
            ...array_map(fn (int $weekday): array => ['weekday' => $weekday, 'branch_id' => $main->id, 'starts_at' => '15:00', 'ends_at' => '20:00'], range(1, 5)),
            ['weekday' => 6, 'branch_id' => $bole->id, 'starts_at' => '08:00', 'ends_at' => '12:00'],
        ]);

        $dayOff = $gym->today()->addDays(10);
        TrainerTimeOff::add($selam, $dayOff, $dayOff, 'Family event', $selam, CarbonImmutable::now());
        $this->command?->info('Abebe and Selam have working hours, and Selam a day off.');

        return true;
    }

    /**
     * A fourth member bought 5 sessions with Abebe in the app yesterday and
     * paid with Chapa (ADR 0053), once.
     */
    private function boughtInTheApp(Organization $gym): bool
    {
        if (TrainingPack::query()->where('sold_in_app', true)->exists()) {
            return false;
        }

        $abebe = $gym->staff()->whereRelation('user', 'email', 'trainer1@demo-gym.test')->first();
        $five = TrainingPackage::query()->where('name', '5 sessions')->first();
        $member = Member::query()->whereNull('erased_at')->whereNotIn('id', TrainingPack::query()->select('member_id'))->orderBy('id')->first();
        $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();

        if ($abebe === null || $five === null || $member === null) {
            return false;
        }

        $yesterday = $gym->today()->subDay();
        $pack = TrainingPack::buyInApp($member, $five, $abebe, $main, $yesterday);

        if ($pack === null) {
            return false;
        }

        Payment::receive($pack, $five->price, PaymentMethod::Chapa, 'DEMO'.$pack->id, $main, $yesterday, null);
        $this->command?->info("{$member->full_name} bought 5 sessions with Abebe in the app.");

        return true;
    }

    /**
     * The day so many open days after another: Main is closed on Sundays.
     */
    private static function openDaysAfter(CarbonImmutable $day, int $days): CarbonImmutable
    {
        for ($open = 0; $open < $days; $open += $day->isSunday() ? 0 : 1) {
            $day = $day->addDay();
        }

        return $day;
    }

    private function trainer(Organization $gym, string $email, string $name, string $phone): Staff
    {
        $user = User::query()->firstOrCreate(['email' => $email], ['name' => $name, 'phone' => $phone, 'password' => 'password']);

        return $gym->staff()->firstOrCreate(['user_id' => $user->id], ['role' => StaffRole::Trainer]);
    }

    /**
     * Training sold on a day already past, as the desk would have sold it
     * then: selling today refuses a past first day.
     */
    private function soldOn(Member $member, TrainingPackage $package, Staff $trainer, int $branchId, CarbonImmutable $startsOn, Staff $soldBy): TrainingPack
    {
        $pack = new TrainingPack;
        $pack->forceFill([
            'organization_id' => $member->organization_id,
            'member_id' => $member->id,
            'training_package_id' => $package->id,
            'trainer_staff_id' => $trainer->id,
            'branch_id' => $branchId,
            'sold_by_staff_id' => $soldBy->id,
            'sessions_count' => $package->sessions_count,
            'price' => $package->price,
            'starts_on' => $startsOn,
            'ends_on' => $package->endsOnFor($startsOn),
            'created_at' => $startsOn->setTime(9, 0),
        ])->save();

        return $pack;
    }
}

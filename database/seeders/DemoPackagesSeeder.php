<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Events\ClassPlaceGiven;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Identity\Models\User;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Branch;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Packages\Feature;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\PlatformBilling\Enums\GymPaymentMethod;
use App\Domains\PlatformBilling\Events\GymInvoiceIssued;
use App\Domains\PlatformBilling\Events\GymInvoicePaid;
use App\Domains\PlatformBilling\Events\GymPlanChanged;
use App\Domains\PlatformBilling\Models\GymInvoice;
use App\Domains\PlatformBilling\Models\GymSubscription;
use App\Domains\PlatformBilling\Models\PlatformPlan;
use App\Domains\PlatformBilling\SubscriptionTerms;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * A small gym that moved to a smaller platform plan (ADR 0081): Adama
 * Fitness was on Standard, ran Yoga and sold a member 10 classes, and is on
 * Starter now that the month it paid for is over. So its staff finish the
 * classes that are left and start nothing new, and its owner sees what the
 * other plans add. `make demo` runs it last; it adds nothing the second
 * time, and messages nobody.
 */
class DemoPackagesSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $this->call(PlatformPlanSeeder::class);

        if (Organization::query()->where('slug', 'adama-fitness')->exists()) {
            $this->command?->info('Adama Fitness is already there.');

            return;
        }

        $starter = $this->plan('Starter');

        if (in_array(Feature::Classes, $starter->features(), true)) {
            $this->command?->warn('The platform plans are from before they differed. Run make fresh first to see a gym on a smaller plan.');

            return;
        }

        $now = CarbonImmutable::now();

        Event::fakeFor(fn () => DB::transaction(function () use ($currentOrganization, $starter, $now): void {
            $gym = Organization::query()->create(['name' => 'Adama Fitness', 'slug' => 'adama-fitness']);
            $main = $currentOrganization->run($gym, fn (): Branch => $gym->branches()->create(['code' => 'MAIN', 'name' => 'Main Branch']));
            $owner = $currentOrganization->run($gym, fn (): Staff => $this->staff($gym, 'Adama Fitness Owner', 'owner@adama-fitness.test', '+251911000040', StaffRole::Owner));
            $currentOrganization->run($gym, fn () => $this->staff($gym, 'Adama Receptionist', 'frontdesk@adama-fitness.test', '+251911000041', StaffRole::Receptionist)->assignToBranches($main));
            $admin = User::query()->where('email', 'billing@platform.test')->first() ?? $owner->user;

            // On Standard for a month that ended a few days ago.
            $this->at($now->subDays(35), function () use ($gym, $admin): void {
                GymSubscription::start($gym, new SubscriptionTerms($this->plan('Standard')));
                $this->pay(GymInvoice::issueDue($gym)[0], 'FT26DEMO0041', $admin);
            });
            $this->at($now->subDays(25), fn () => $currentOrganization->run($gym, fn () => $this->sellClasses($gym, $main, $owner)));

            // Then on Starter, which has no classes, and paid.
            $this->at($now->subDays(12), fn () => GymSubscription::of($gym)?->change(new SubscriptionTerms($starter)));
            $this->at($now->subDays(6), fn () => array_map(fn (GymInvoice $invoice) => $this->pay($invoice, 'FT26DEMO0042', $admin), GymInvoice::issueDue($gym)));

            $currentOrganization->run($gym, function () use ($now): void {
                ClassSchedule::query()->get()->each(fn (ClassSchedule $schedule): int => $schedule->makeClassesAhead($now));
                $member = Member::query()->firstOrFail();
                GroupClass::query()->notCancelled()->where('starts_at', '>', $now)->orderBy('starts_at')->first()?->book($member, null, $now);
            });
        }), [PaymentRecorded::class, ClassPlaceGiven::class, GymInvoiceIssued::class, GymInvoicePaid::class, GymPlanChanged::class]);

        $this->command?->info('Adama Fitness moved from Standard to Starter, with a class pass still in use.');
    }

    /**
     * Yoga every Monday and Thursday, and a member's pass of 10 classes.
     */
    private function sellClasses(Organization $gym, Branch $main, Staff $owner): void
    {
        $yoga = new ClassType(['name' => 'Yoga', 'description' => 'Stretching and breathing for every level.']);
        $yoga->save();

        foreach ([1, 4] as $weekday) {
            ClassSchedule::start($yoga, $main, null, $weekday, '07:00', 60, 12, 'Hall', $gym->today(), null, $owner, CarbonImmutable::now());
        }

        $tenClasses = new ClassPassType(['name' => '10 classes', 'description' => 'Any group class, within 60 days.', 'classes_count' => 10, 'valid_days' => 60, 'price' => Money::of('1,500')]);
        $tenClasses->save();
        $member = new Member(['full_name' => 'Liya Mekonnen', 'phone' => '0911000042']);
        $member->homeBranch()->associate($main);
        $member->save();
        $pass = ClassPass::sell($member, $tenClasses, $main, $owner);
        Payment::receive($pass, Money::of('1,500'), PaymentMethod::Cash, null, $main, $gym->today(), $owner);
    }

    private function staff(Organization $gym, string $name, string $email, string $phone, StaffRole $role): Staff
    {
        $user = User::query()->firstOrCreate(['email' => $email], ['name' => $name, 'phone' => $phone, 'password' => 'password']);

        return $gym->staff()->create(['user_id' => $user->id, 'role' => $role]);
    }

    private function pay(GymInvoice $invoice, string $reference, User $admin): void
    {
        $invoice->recordPayment($invoice->total, GymPaymentMethod::BankTransfer, $reference, CarbonImmutable::parse(CarbonImmutable::now('Africa/Addis_Ababa')->toDateString()), $admin);
    }

    /**
     * Do something as if it were then.
     *
     * @template T
     *
     * @param  callable(): T  $what
     * @return T
     */
    private function at(CarbonImmutable $moment, callable $what): mixed
    {
        $real = CarbonImmutable::hasTestNow() ? CarbonImmutable::getTestNow() : null;
        CarbonImmutable::setTestNow($moment);

        try {
            return $what();
        } finally {
            CarbonImmutable::setTestNow($real);
        }
    }

    private function plan(string $name): PlatformPlan
    {
        return PlatformPlan::query()->where('name', $name)->firstOrFail();
    }
}

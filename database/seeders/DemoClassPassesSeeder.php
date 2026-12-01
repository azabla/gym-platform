<?php

namespace Database\Seeders;

use App\Domains\Billing\Enums\PaymentMethod;
use App\Domains\Billing\Events\PaymentRecorded;
use App\Domains\Billing\Models\Payment;
use App\Domains\Classes\Models\ClassPass;
use App\Domains\Classes\Models\ClassPassType;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shared\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Class passes at Demo Gym (ADR 0057): "10 classes" covering every class and
 * a Yoga drop-in, both sold at every branch. A member whose plan doesn't
 * include Yoga buys 10 classes at the desk, pays half, and books the next
 * Yoga class with it. Run it after DemoClassesSeeder, as `make demo` does;
 * it adds nothing the second time, and tells no member.
 */
class DemoClassPassesSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (ClassPassType::query()->withTrashed()->exists()) {
                $this->command?->info('Demo Gym already sells class passes.');

                return false;
            }

            $yoga = ClassType::query()->where('name', 'Yoga')->first();

            if ($yoga === null) {
                $this->command?->warn('Run DemoClassesSeeder first: Demo Gym runs no Yoga.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();

            $tenClasses = new ClassPassType(['name' => '10 classes', 'description' => 'Any group class, within 60 days.', 'classes_count' => 10, 'valid_days' => 60, 'price' => Money::of('1,500')]);
            $tenClasses->save();
            $dropIn = new ClassPassType(['name' => 'Yoga drop-in', 'description' => 'One Yoga class, on the day.', 'classes_count' => 1, 'valid_days' => 1, 'price' => Money::of('200')]);
            $dropIn->save();
            $dropIn->coverOnly($yoga);

            $nextYoga = GroupClass::query()->where('class_type_id', $yoga->id)->notCancelled()->where('starts_at', '>', CarbonImmutable::now())->orderBy('starts_at')->first();
            $member = Member::query()->whereNull('erased_at')->orderBy('id')->get()
                ->first(fn (Member $member): bool => $nextYoga !== null && ! $nextYoga->canBeTakenBy($member) && $nextYoga->refusalToBook($member, CarbonImmutable::now()) !== null);

            if ($member !== null && $nextYoga !== null) {
                $pass = ClassPass::sell($member, $tenClasses, $main, $owner);
                Payment::receive($pass, Money::of('750'), PaymentMethod::Cash, null, $main, $gym->today(), $owner);
                $nextYoga->book($member, $owner, CarbonImmutable::now());
            }

            $this->command?->info('Demo Gym sells class passes, and one member books Yoga with one.');

            return true;
        }), [PaymentRecorded::class]);
    }
}

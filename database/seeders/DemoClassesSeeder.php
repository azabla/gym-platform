<?php

namespace Database\Seeders;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Events\ClassPlaceGiven;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\ClassSchedule;
use App\Domains\Classes\Models\ClassType;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Members\Models\Member;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Group classes at Demo Gym (ADR 0055): Boxing in every plan and Yoga in the
 * dearest plan only, on the weekly timetable at Main, with places booked in
 * the coming classes and yesterday's Boxing with who came. Run it after the
 * base seed, as `make demo` does; it adds nothing the second time, and tells
 * no member.
 */
class DemoClassesSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        Event::fakeFor(fn () => $currentOrganization->run($gym, function () use ($gym): bool {
            if (ClassType::query()->withTrashed()->exists()) {
                $this->command?->info('Demo Gym already runs classes.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $main = $gym->branches()->where('code', 'MAIN')->firstOrFail();
            $trainer = $gym->staff()->where('role', StaffRole::Trainer)->orderBy('id')->first();
            $now = CarbonImmutable::now();

            $boxing = new ClassType(['name' => 'Boxing', 'description' => 'Pads, bags and footwork. Gloves are lent at the desk.']);
            $boxing->save();
            $yoga = new ClassType(['name' => 'Yoga', 'description' => 'Stretching and breathing for every level.']);
            $yoga->save();
            $dearest = Plan::query()->orderByDesc('price_minor')->first();

            if ($dearest !== null) {
                $yoga->includeOnlyIn($dearest);
            }

            foreach ([1, 3, 5] as $weekday) {
                ClassSchedule::start($boxing, $main, $trainer, $weekday, '18:00', 60, 12, 'Studio 1', $gym->today(), null, $owner, $now);
            }

            foreach ([2, 4] as $weekday) {
                ClassSchedule::start($yoga, $main, null, $weekday, '07:00', 60, 15, 'Studio 2', $gym->today(), null, $owner, $now);
            }

            $members = Member::query()->whereNull('erased_at')->orderBy('id')->limit(6)->get();

            foreach (GroupClass::query()->where('class_type_id', $boxing->id)->orderBy('starts_at')->limit(2)->get() as $groupClass) {
                foreach ($members as $member) {
                    if ($groupClass->refusalToBook($member, $now) === null) {
                        $groupClass->book($member, null, $now);
                    }
                }
            }

            $yesterday = new GroupClass;
            $yesterday->forceFill([
                'organization_id' => $gym->id,
                'class_type_id' => $boxing->id,
                'branch_id' => $main->id,
                'trainer_staff_id' => $trainer?->id,
                'starts_at' => CarbonImmutable::parse($gym->today()->subDay()->toDateString().' 18:00', $gym->timezone)->utc(),
                'minutes' => 60,
                'capacity' => 12,
                'room' => 'Studio 1',
            ])->save();

            foreach ($members->take(4)->values() as $index => $member) {
                $booking = new ClassBooking;
                $booking->forceFill([
                    'organization_id' => $gym->id,
                    'group_class_id' => $yesterday->id,
                    'member_id' => $member->id,
                    'status' => $index === 3 ? ClassBookingStatus::NoShow : ClassBookingStatus::Attended,
                    'marked_at' => $yesterday->starts_at->addMinutes(10),
                    'marked_by_staff_id' => $trainer?->id ?? $owner->id,
                ])->save();
            }

            $this->command?->info('Demo Gym runs Boxing and Yoga on a weekly timetable, with places booked.');

            return true;
        }), [ClassPlaceGiven::class]);
    }
}

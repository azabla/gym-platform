<?php

namespace Database\Seeders;

use App\Domains\Classes\Enums\ClassBookingStatus;
use App\Domains\Classes\Models\ClassBooking;
use App\Domains\Classes\Models\GroupClass;
use App\Domains\Memberships\Models\Membership;
use App\Domains\Memberships\Models\Plan;
use App\Domains\Organizations\Enums\StaffRole;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Classes on visit packs at Demo Gym (ADR 0063): a member on "10 Visits"
 * valid today is booked into the next class their plan includes, which
 * holds one of their visits. Run it after DemoClassesSeeder, as `make demo`
 * does; it adds nothing the second time.
 */
class DemoVisitPackClassesSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): bool {
            $tenVisits = Plan::query()->where('name', '10 Visits')->first();
            $today = $gym->today()->toDateString();
            $packs = $tenVisits === null ? collect() : Membership::query()->where('plan_id', $tenVisits->id)->notCancelled()
                ->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)->with('member')->orderBy('id')->get();

            if ($packs->isEmpty()) {
                $this->command?->warn('No member is on 10 Visits today: run DemoActivitySeeder first.');

                return false;
            }

            if (ClassBooking::query()->whereIn('member_id', $packs->pluck('member_id'))->whereNull('class_pass_id')->where('status', ClassBookingStatus::Booked)->exists()) {
                $this->command?->info('A member on 10 Visits has a class booked already.');

                return false;
            }

            $owner = $gym->staff()->where('role', StaffRole::Owner)->firstOrFail();
            $classes = GroupClass::query()->notCancelled()->where('starts_at', '>', CarbonImmutable::now())->orderBy('starts_at')->limit(50)->get();

            foreach ($packs as $pack) {
                $member = $pack->member;
                $groupClass = $member === null ? null : $classes->first(fn (GroupClass $class): bool => $class->canBeTakenBy($member) && $class->refusalToBook($member, CarbonImmutable::now()) === null);

                if ($member !== null && $groupClass !== null) {
                    $groupClass->book($member, $owner, CarbonImmutable::now());
                    $this->command?->info("{$member->full_name}, on 10 Visits, is booked into {$groupClass->classType?->name}, which holds a visit.");

                    return true;
                }
            }

            $this->command?->warn('No class to come suits a member on 10 Visits.');

            return false;
        });
    }
}

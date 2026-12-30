<?php

namespace Database\Seeders;

use App\Domains\Organizations\Enums\LeaveKind;
use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Models\Staff;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Events\LeaveAnswered;
use App\Domains\Shifts\Events\LeaveAsked;
use App\Domains\Shifts\Events\SwapMoved;
use App\Domains\Shifts\Models\LeaveRequest;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Models\ShiftSwap;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Event;

/**
 * Time off and swaps to try at Demo Gym (ADR 0085). The receptionist has
 * annual leave in two weeks and unpaid leave after it; Marta asks for some.
 * An exchange between them waits for approval, Marta asks the receptionist
 * to take a shift, and the receptionist offers one to everyone. `make demo`
 * runs it after DemoPaySeeder; it adds nothing the second time, and tells
 * nobody.
 */
class DemoShiftRequestsSeeder extends Seeder
{
    public function run(CurrentOrganization $currentOrganization): void
    {
        $gym = Organization::query()->where('slug', 'demo-gym')->firstOrFail();

        $currentOrganization->run($gym, function () use ($gym): void {
            $desk = Staff::query()->whereRelation('user', 'email', 'frontdesk@demo-gym.test')->firstOrFail();
            $marta = Staff::query()->whereRelation('user', 'name', 'Marta Haile')->first();

            if ($marta === null || LeaveRequest::query()->exists()) {
                $this->command?->info($marta === null ? 'Marta Haile is not there. Run DemoShiftsSeeder first.' : 'Demo Gym already has requests for time off.');

                return;
            }

            Event::fakeFor(fn () => $this->ask($gym, $desk, $marta), [LeaveAsked::class, LeaveAnswered::class, SwapMoved::class]);
            $this->command?->info('Demo Gym has time off and swaps to answer under Shifts > Requests.');
        });
    }

    private function ask(Organization $gym, Staff $desk, Staff $marta): void
    {
        $now = CarbonImmutable::now();
        $owner = Staff::query()->whereRelation('user', 'email', 'owner@demo-gym.test')->firstOrFail();
        // Mondays, so that no day asked for is a Sunday.
        $inTwoWeeks = $gym->today()->addWeek()->next(CarbonImmutable::MONDAY);

        LeaveRequest::ask($desk, LeaveKind::Annual, $inTwoWeeks, $inTwoWeeks->addDays(2), 'Family visit')->approve($owner, $now);
        LeaveRequest::ask($desk, LeaveKind::Unpaid, $inTwoWeeks->addDays(3), $inTwoWeeks->addDays(3), 'One day more')->approve($owner, $now);
        LeaveRequest::ask($marta, LeaveKind::Annual, $inTwoWeeks->addWeek(), $inTwoWeeks->addWeek()->addDays(4), 'My sister\'s wedding');

        // The next days both work, from the day after tomorrow.
        $days = Shift::query()->where('staff_id', $desk->id)->onTheRota()
            ->where('day', '>', $gym->today()->addDay()->toDateString())
            ->orderBy('day')->limit(3)->get();
        $martasOn = fn (CarbonImmutable $day): Shift => Shift::query()->where('staff_id', $marta->id)->onTheRota()->onDays($day, $day)->firstOrFail();
        [$first, $second, $third] = $days->all();

        ShiftSwap::ask($first, $marta, $martasOn($first->day), 'I have a class that morning', $now)->accept($marta, $now);
        ShiftSwap::ask($martasOn($second->day), $desk, null, 'My son has a school day', $now);
        ShiftSwap::offer($third, null, $now);
    }
}

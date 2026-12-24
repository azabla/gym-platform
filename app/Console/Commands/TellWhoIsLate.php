<?php

namespace App\Console\Commands;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use App\Domains\Shifts\Enums\ShiftState;
use App\Domains\Shifts\Models\Shift;
use App\Domains\Shifts\Standings\ShiftStandings;
use App\Notifications\SomeoneIsLate;
use App\Notifications\StaffRecipients;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Tells a branch's owners and managers that someone hasn't come for their
 * shift (ADR 0079), once a shift, as soon as they are late by the gym's
 * minutes. Runs every five minutes over the gyms that aren't paused.
 */
class TellWhoIsLate extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shifts:tell-who-is-late';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Tell owners and managers who hasn\'t come for their shift';

    public function handle(CurrentOrganization $currentOrganization): int
    {
        $now = CarbonImmutable::now();
        $told = 0;

        foreach (Organization::query()->active()->get() as $gym) {
            $told += $currentOrganization->run($gym, fn (): int => $this->tellAt($gym, $now));
        }

        $this->info("Told of {$told} late.");

        return self::SUCCESS;
    }

    private function tellAt(Organization $gym, CarbonImmutable $now): int
    {
        $shifts = Shift::query()
            ->onTheRota()
            ->whereNull('late_told_at')
            ->where('starts_at', '<=', $now->utc())
            ->where('ends_at', '>', $now->utc())
            ->whereHas('staff', fn ($staff) => $staff->whereNull('deleted_at'))
            ->with(['staff.user', 'branch'])
            ->get();
        $standings = ShiftStandings::of($gym, $shifts, $now);
        $told = 0;

        foreach ($shifts as $shift) {
            if ($standings[$shift->id]->state !== ShiftState::Late) {
                continue;
            }

            Notification::send(StaffRecipients::forTheRotaAt($shift->branch()->firstOrFail())->except([$shift->staff_id]), SomeoneIsLate::for($shift));
            $shift->forceFill(['late_told_at' => $now->utc()])->save();
            $told++;
        }

        return $told;
    }
}

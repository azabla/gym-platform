<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\RunsForEachGym;
use App\Domains\Organizations\Models\BranchClosure;
use App\Domains\Organizations\Models\GymRules;
use App\Domains\Organizations\Models\Organization;
use App\Notifications\BranchClosureMessages;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class SendClosureReminders extends Command
{
    use RunsForEachGym;

    /** Members told about a closure this recently aren't reminded of it. */
    private const TOLD_RECENTLY_DAYS = 2;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'notifications:send-closure-reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind members the day before their branch is closed or keeps other hours';

    /**
     * Run every hour; from 09:00 where each gym is, the members of a branch
     * closed tomorrow, or open other hours, get a push and an inbox message,
     * once, unless they were told in the last 2 days (when it was added). See
     * ADR 0039.
     */
    public function handle(): int
    {
        $reminded = $this->forEachGym(Organization::query()->active()->orderBy('id')->get(), fn (Organization $organization): int => GymRules::remindersHaveStarted($organization)
            ? $this->remindAt($organization)
            : 0);

        $this->info("Reminded members of {$reminded} ".Str::plural('closure', $reminded).'.');

        return $this->outcome();
    }

    private function remindAt(Organization $organization): int
    {
        $closures = BranchClosure::query()
            ->with(['branch', 'organization'])
            ->whereDate('starts_on', $organization->today()->addDay()->toDateString())
            ->whereNull('reminded_at')
            ->get();

        $reminded = 0;
        $toldRecently = CarbonImmutable::now()->subDays(self::TOLD_RECENTLY_DAYS);

        foreach ($closures as $closure) {
            if ($closure->members_told_at === null || $closure->members_told_at->lt($toldRecently)) {
                BranchClosureMessages::tellMembersOf($closure);
                $reminded++;
            }

            $closure->forceFill(['reminded_at' => CarbonImmutable::now()])->save();
        }

        return $reminded;
    }
}

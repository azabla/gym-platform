<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Notifications\Sms\SmsCounts;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What is wrong with the system, for platform admins to hear of (ADR 0084):
 * failed jobs, a queue that stands still, scheduled commands that failed or
 * are late, and SMS that don't go out. health:check looks every five minutes
 * and keeps what it finds, so everyone sees the same and since when.
 *
 * @phpstan-type Open array{problem: SystemProblem, started_at: CarbonImmutable}
 */
final readonly class SystemProblems
{
    public const CHECK_COMMAND = 'health:check';

    /** After this long without a check, the checks themselves have stopped. */
    public const CHECKS_STOPPED_MINUTES = 15;

    /** How many SMS must fail in an hour, and more than were sent, to be a problem. */
    public const SMS_FAILED = 5;

    public function __construct(private SystemHealth $health) {}

    /**
     * Look for problems now, and keep when each began and when it was over.
     */
    public function check(): void
    {
        $now = CarbonImmutable::now();
        $found = $this->find();

        DB::transaction(function () use ($found, $now): void {
            foreach ($found as $problem) {
                $row = ['problem' => $problem->problem, 'details' => json_encode($problem->details, JSON_THROW_ON_ERROR)];
                $isOpen = DB::table('platform_alerts')->where('key', $problem->key)->whereNull('over_at')->exists();

                DB::table('platform_alerts')->updateOrInsert(['key' => $problem->key], $isOpen ? $row : [...$row, 'started_at' => $now, 'over_at' => null]);
            }

            DB::table('platform_alerts')
                ->whereNull('over_at')
                ->whereNotIn('key', array_map(fn (SystemProblem $problem): string => $problem->key, $found))
                ->update(['over_at' => $now]);
        });
    }

    /**
     * The problems there are, as the last check found them, the oldest first.
     *
     * @return list<Open>
     */
    public function open(): array
    {
        return array_values(DB::table('platform_alerts')->whereNull('over_at')->orderBy('started_at')->orderBy('key')->get()
            ->map(fn (object $row): array => [
                'problem' => self::problemOf($row),
                'started_at' => CarbonImmutable::parse((string) $row->started_at),
            ])->all());
    }

    /**
     * The problems to text admins about now: one they weren't told of since
     * it began, unless it is back within the hour, and one that still lasts a
     * day after they were told.
     *
     * @return list<SystemProblem>
     */
    public function toText(): array
    {
        $now = CarbonImmutable::now();

        return array_values(DB::table('platform_alerts')
            ->whereNull('over_at')
            ->where(fn (Builder $query) => $query->whereNull('texted_at')
                ->orWhere('texted_at', '<=', $now->subDay())
                ->orWhere(fn (Builder $back) => $back->whereColumn('texted_at', '<', 'started_at')->where('texted_at', '<=', $now->subHour())))
            ->orderBy('started_at')
            ->orderBy('key')
            ->get()
            ->map(fn (object $row): SystemProblem => self::problemOf($row))
            ->all());
    }

    /**
     * Keep that admins were told of the problems.
     *
     * @param  list<SystemProblem>  $problems
     */
    public function texted(array $problems): void
    {
        DB::table('platform_alerts')
            ->whereIn('key', array_map(fn (SystemProblem $problem): string => $problem->key, $problems))
            ->update(['texted_at' => CarbonImmutable::now()]);
    }

    /**
     * When the checks last ran, if they have stopped; null while they run, or
     * when they never ran here.
     */
    public function checksStoppedSince(): ?CarbonImmutable
    {
        $last = $this->lastCheckedAt();

        return $last !== null && $last->lessThan(CarbonImmutable::now()->subMinutes(self::CHECKS_STOPPED_MINUTES)) ? $last : null;
    }

    /**
     * Whether all is well, for a service outside to watch: also not when
     * nobody is checking.
     */
    public function areNone(): bool
    {
        return $this->lastCheckedAt() !== null
            && $this->checksStoppedSince() === null
            && DB::table('platform_alerts')->whereNull('over_at')->doesntExist();
    }

    private function lastCheckedAt(): ?CarbonImmutable
    {
        $last = DB::table('scheduled_runs')->where('command', self::CHECK_COMMAND)->value('succeeded_at');

        return $last === null ? null : CarbonImmutable::parse((string) $last);
    }

    /**
     * @return list<SystemProblem>
     */
    private function find(): array
    {
        return [...$this->withJobs(), ...$this->withCommands(), ...$this->withSms()];
    }

    /**
     * @return list<SystemProblem>
     */
    private function withJobs(): array
    {
        try {
            $jobs = $this->health->jobs();
        } catch (Throwable $failure) {
            report($failure);

            return [new SystemProblem('queue_unreachable', 'queue_unreachable')];
        }

        $problems = [];
        $waitingSince = $jobs['oldest_waiting_since'];

        if ($jobs['failed_last_24_hours'] > 0) {
            $problems[] = new SystemProblem('failed_jobs', 'failed_jobs', ['count' => $jobs['failed_last_24_hours']]);
        }

        if ($waitingSince !== null && $waitingSince->lessThan(CarbonImmutable::now()->subMinutes(SystemHealth::LONGEST_WAIT_MINUTES))) {
            $problems[] = new SystemProblem('jobs_waiting', 'jobs_waiting', ['count' => (int) $waitingSince->diffInMinutes(CarbonImmutable::now())]);
        }

        return $problems;
    }

    /**
     * @return list<SystemProblem>
     */
    private function withCommands(): array
    {
        $problems = [];

        foreach ($this->health->commands() as $command) {
            // This check can't tell on itself: checksStoppedSince() does.
            if ($command['command'] === self::CHECK_COMMAND || ! in_array($command['state'], [SystemHealth::FAILED, SystemHealth::LATE], true)) {
                continue;
            }

            $problems[] = new SystemProblem(
                'scheduled:'.$command['command'],
                $command['state'] === SystemHealth::FAILED ? 'scheduled_failed' : 'scheduled_late',
                ['command' => $command['command']],
            );
        }

        return $problems;
    }

    /**
     * @return list<SystemProblem>
     */
    private function withSms(): array
    {
        $lastHour = SmsCounts::ofTheLastHour();

        return $lastHour['failed'] >= self::SMS_FAILED && $lastHour['failed'] > $lastHour['sent']
            ? [new SystemProblem('sms_failing', 'sms_failing', ['count' => $lastHour['failed']])]
            : [];
    }

    private static function problemOf(object $row): SystemProblem
    {
        /** @var array<string, int|string> $details */
        $details = (array) json_decode((string) $row->details, true);

        return new SystemProblem((string) $row->key, (string) $row->problem, $details);
    }
}

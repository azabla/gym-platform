<?php

declare(strict_types=1);

namespace App\Dashboards;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * How the system itself is doing, for every platform admin (ADR 0083): jobs
 * that failed or wait too long, and each scheduled command's last run and
 * whether it is late, the nightly backup included. It never shows what a job
 * was about, only its kind.
 *
 * @phpstan-type Command array{command: string, about: string, state: string, succeeded_at: CarbonImmutable|null, failed_at: CarbonImmutable|null, seconds: float|null, next_at: CarbonImmutable|null}
 */
final readonly class SystemHealth
{
    public const ON_TIME = 'On time';

    public const LATE = 'Late';

    public const FAILED = 'Failed';

    public const NOT_YET = 'Not run yet';

    public const NOT_HERE = 'Not on this server';

    /** How many minutes past its time a scheduled command is late. */
    public const GRACE_MINUTES = 10;

    /** How many minutes a job may wait before something is wrong. */
    public const LONGEST_WAIT_MINUTES = 5;

    public function __construct(private Application $app, private Kernel $console) {}

    /**
     * @return array{failed_last_24_hours: int, failed: int, waiting: int, oldest_waiting_since: CarbonImmutable|null}
     */
    public function jobs(): array
    {
        $oldest = Queue::connection()->creationTimeOfOldestPendingJob();

        return [
            'failed_last_24_hours' => DB::table('failed_jobs')->where('failed_at', '>=', CarbonImmutable::now()->subDay())->count(),
            'failed' => DB::table('failed_jobs')->count(),
            'waiting' => Queue::connection()->pendingSize(),
            'oldest_waiting_since' => $oldest === null ? null : CarbonImmutable::createFromTimestamp($oldest),
        ];
    }

    /**
     * Kinds of job that failed, the latest first: which job, which error, how
     * many times and when last. The error's own words are left out, as they
     * can hold a member's phone or name. The payload is read as text: a queued
     * message holds null characters, which PostgreSQL refuses to read as JSON.
     *
     * @return list<array{job: string, error: string, times: int, last_at: CarbonImmutable}>
     */
    public function failedJobs(int $most = 20): array
    {
        $rows = DB::table('failed_jobs')
            ->selectRaw("substring(payload from '\"displayName\":\"([^\"]+)\"') AS job, substring(exception from '^[A-Za-z0-9_\\\\]+') AS error, COUNT(*) AS times, MAX(failed_at) AS last_at")
            ->groupByRaw('1, 2')
            ->orderByDesc('last_at')
            ->limit($most)
            ->get();

        return array_values($rows->map(fn (object $row): array => [
            'job' => class_basename((string) $row->job),
            'error' => class_basename((string) $row->error),
            'times' => (int) $row->times,
            'last_at' => CarbonImmutable::parse((string) $row->last_at),
        ])->all());
    }

    /**
     * Every scheduled command, those needing a look first.
     *
     * @return list<Command>
     */
    public function commands(): array
    {
        // Listing the commands loads routes/console.php, which a web request doesn't.
        $artisan = $this->console->all();
        $runs = DB::table('scheduled_runs')->get()->keyBy('command');
        $keptSince = $runs->min('created_at');
        $commands = [];

        foreach ($this->app->make(Schedule::class)->events() as $task) {
            $name = self::nameOf($task);

            if ($name === null) {
                continue;
            }

            $run = $runs->get($name);
            $succeededAt = isset($run->succeeded_at) ? CarbonImmutable::parse((string) $run->succeeded_at) : null;
            $failedAt = isset($run->failed_at) ? CarbonImmutable::parse((string) $run->failed_at) : null;
            $isHere = $task->runsInEnvironment((string) $this->app->environment());

            $commands[] = [
                'command' => $name,
                'about' => isset($artisan[$name]) ? $artisan[$name]->getDescription() : '',
                'state' => $isHere ? self::stateOf($task, $succeededAt, $failedAt, $keptSince === null ? null : CarbonImmutable::parse((string) $keptSince)) : self::NOT_HERE,
                'succeeded_at' => $succeededAt,
                'failed_at' => $failedAt,
                'seconds' => isset($run->seconds) ? (float) $run->seconds : null,
                'next_at' => $isHere ? CarbonImmutable::instance($task->nextRunDate(CarbonImmutable::now())) : null,
            ];
        }

        $order = [self::FAILED, self::LATE, self::NOT_YET, self::ON_TIME, self::NOT_HERE];
        usort($commands, fn (array $one, array $other): int => [array_search($one['state'], $order, true), $one['command']] <=> [array_search($other['state'], $order, true), $other['command']]);

        return $commands;
    }

    /**
     * The artisan command a scheduled task runs, such as "db:backup".
     */
    public static function nameOf(Event $task): ?string
    {
        return preg_match('/artisan[\'"]?\s+([\w:-]+)/', (string) $task->command, $found) === 1 ? $found[1] : null;
    }

    /**
     * Late when it hasn't run well since the last time it was due. One that
     * never ran is late only if it was due after runs began to be kept.
     */
    private static function stateOf(Event $task, ?CarbonImmutable $succeededAt, ?CarbonImmutable $failedAt, ?CarbonImmutable $keptSince): string
    {
        if ($failedAt !== null && ($succeededAt === null || $failedAt->greaterThan($succeededAt))) {
            return self::FAILED;
        }

        $dueAt = CarbonImmutable::instance((new CronExpression($task->expression))->getPreviousRunDate(
            CarbonImmutable::now()->subMinutes(self::GRACE_MINUTES),
            allowCurrentDate: true,
            timeZone: is_string($task->timezone) ? $task->timezone : null,
        ));

        return match (true) {
            $succeededAt !== null => $succeededAt->lessThan($dueAt) ? self::LATE : self::ON_TIME,
            $keptSince !== null && $keptSince->lessThan($dueAt) => self::LATE,
            default => self::NOT_YET,
        };
    }
}

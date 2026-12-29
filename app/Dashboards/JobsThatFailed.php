<?php

declare(strict_types=1);

namespace App\Dashboards;

use App\Domains\Activity\Enums\PlatformAction;
use App\Domains\Activity\PlatformLog;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Notifications\PasswordLinkNotification;
use App\Domains\Identity\Notifications\SignInCodeNotification;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Background jobs that failed for good, by kind: the same job with the same
 * error (ADR 0084). Admins see how many, try them again or remove them, and
 * never see what one was about, as it can name a member.
 *
 * @phpstan-type Kind array{__key: string, job: string, error: string, times: int, can_try: int, last_at: CarbonImmutable}
 */
final readonly class JobsThatFailed
{
    /** Older ones aren't tried again: "class in 2 hours" is no use the day after. */
    public const TRY_WITHIN_HOURS = 24;

    /** How many are tried again at once. */
    public const MOST_AT_ONCE = 500;

    /** What has expired by the time anyone looks. */
    private const NEVER_AGAIN = [SignInCodeNotification::class, PasswordLinkNotification::class];

    /** The payload is read as text: a queued message holds null characters, which PostgreSQL refuses to read as JSON. */
    private const JOB_SQL = "COALESCE(substring(payload from '\"displayName\":\"([^\"]+)\"'), '')";

    private const ERROR_SQL = "COALESCE(substring(exception from '^[A-Za-z0-9_\\\\]+'), '')";

    public function __construct(private Kernel $console) {}

    /**
     * The kinds, the latest first. The error's own words are left out, as
     * they can hold a member's phone or name.
     *
     * @return list<Kind>
     */
    public function kinds(int $most = 20): array
    {
        $rows = DB::table('failed_jobs')
            ->selectRaw(self::JOB_SQL.' AS job, '.self::ERROR_SQL.' AS error, COUNT(*) AS times, COUNT(*) FILTER (WHERE failed_at >= ?) AS recent, MAX(failed_at) AS last_at', [self::triedSince()])
            ->groupByRaw('1, 2')
            ->orderByDesc('last_at')
            ->limit($most)
            ->get();

        return array_values($rows->map(fn (object $row): array => [
            '__key' => self::keyOf((string) $row->job, (string) $row->error),
            'job' => class_basename(self::classOf((string) $row->job)),
            'error' => class_basename((string) $row->error),
            'times' => (int) $row->times,
            'can_try' => self::isEverTriedAgain((string) $row->job) ? (int) $row->recent : 0,
            'last_at' => CarbonImmutable::parse((string) $row->last_at),
        ])->all());
    }

    /**
     * Put those of the kind that failed lately back in the queue, and say how
     * many. One that fails again comes back to the list. One that can't be
     * read any more, as what it was about is gone, stays there as broken and
     * doesn't stop the others.
     *
     * @return array{tried: int, broken: int}
     */
    public function tryAgain(string $key, ?User $by): array
    {
        $broken = 0;
        $tried = $this->change($key, PlatformAction::FailedJobsTriedAgain, $by, function (Builder $jobs, string $job) use (&$broken): array {
            if (! self::isEverTriedAgain($job)) {
                return [];
            }

            $ids = self::idsOf($jobs->where('failed_at', '>=', self::triedSince())->orderBy('id')->limit(self::MOST_AT_ONCE));

            $tried = array_values(array_filter($ids, $this->isPutBack(...)));
            $broken = count($ids) - count($tried);

            return $tried;
        });

        return ['tried' => $tried, 'broken' => $broken];
    }

    /**
     * Delete every one of the kind, and say how many.
     */
    public function remove(string $key, ?User $by): int
    {
        return $this->change($key, PlatformAction::FailedJobsRemoved, $by, function (Builder $jobs): array {
            $ids = self::idsOf($jobs);
            DB::table('failed_jobs')->whereIn('uuid', $ids)->delete();

            return $ids;
        });
    }

    /**
     * Laravel reads the job before it queues it, which fails for some. Each
     * has its own savepoint, so a failed query doesn't undo the others.
     */
    private function isPutBack(string $id): bool
    {
        try {
            DB::transaction(fn (): int => $this->console->call('queue:retry', ['id' => [$id]]));

            return true;
        } catch (Throwable $exception) {
            report($exception);

            return false;
        }
    }

    /**
     * Do it to the kind's jobs and log it, one admin at a time, so none is
     * put in the queue twice.
     *
     * @param  callable(Builder, string): list<string>  $change  the ids it was done to
     */
    private function change(string $key, PlatformAction $action, ?User $by, callable $change): int
    {
        return DB::transaction(function () use ($key, $action, $by, $change): int {
            DB::select('SELECT pg_advisory_xact_lock(hashtext(?))', ['failed-jobs']);

            $kind = DB::table('failed_jobs')
                ->selectRaw('DISTINCT '.self::JOB_SQL.' AS job, '.self::ERROR_SQL.' AS error')
                ->get()
                ->first(fn (object $row): bool => self::keyOf((string) $row->job, (string) $row->error) === $key);

            if ($kind === null) {
                return 0;
            }

            $ids = $change(
                DB::table('failed_jobs')->whereRaw(self::JOB_SQL.' = ?', [$kind->job])->whereRaw(self::ERROR_SQL.' = ?', [$kind->error]),
                (string) $kind->job,
            );

            if ($ids !== []) {
                PlatformLog::record($action, $by, null, [
                    'job' => class_basename(self::classOf((string) $kind->job)),
                    'error' => class_basename((string) $kind->error),
                    'times' => count($ids),
                ]);
            }

            return count($ids);
        });
    }

    /**
     * @return list<string>
     */
    private static function idsOf(Builder $jobs): array
    {
        return array_values($jobs->pluck('uuid')->map(fn (mixed $id): string => (string) $id)->all());
    }

    private static function triedSince(): CarbonImmutable
    {
        return CarbonImmutable::now()->subHours(self::TRY_WITHIN_HOURS);
    }

    private static function isEverTriedAgain(string $job): bool
    {
        return ! in_array(self::classOf($job), self::NEVER_AGAIN, true);
    }

    /**
     * The job's name as JSON keeps it, with each backslash doubled, as a class.
     */
    private static function classOf(string $job): string
    {
        return str_replace('\\\\', '\\', $job);
    }

    private static function keyOf(string $job, string $error): string
    {
        return md5($job.'|'.$error);
    }
}

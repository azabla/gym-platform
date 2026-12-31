<?php

namespace App\Console\Commands\Concerns;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Organizations\Tenancy\CurrentOrganization;
use Closure;
use Throwable;

/**
 * Doing a scheduled command's work gym by gym, so that one gym's error never
 * keeps the gyms after it from theirs (ADR 0088): the error is reported, the
 * next gym goes on, and the command ends as a failure, which Health shows.
 */
trait RunsForEachGym
{
    private int $failures = 0;

    /**
     * Do the work as each gym, and give what it came to for all of them.
     *
     * @param  iterable<Organization>  $gyms
     * @param  Closure(Organization): int  $work
     */
    protected function forEachGym(iterable $gyms, Closure $work): int
    {
        $total = 0;

        foreach ($gyms as $gym) {
            $total += $this->runAt($gym, fn (): int => $work($gym));
        }

        return $total;
    }

    /**
     * Do the work as the gym, and give what it came to: 0 when it failed.
     *
     * @param  Closure(): int  $work
     */
    protected function runAt(Organization $gym, Closure $work): int
    {
        try {
            return app(CurrentOrganization::class)->run($gym, $work);
        } catch (Throwable $exception) {
            report($exception);
            $this->failures++;
            $this->error("Gym {$gym->id} failed: ".$exception::class);

            return 0;
        }
    }

    /**
     * How the command ended: as a failure when any gym's work failed.
     */
    protected function outcome(): int
    {
        return $this->failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}

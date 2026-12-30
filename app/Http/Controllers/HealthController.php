<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Dashboards\SystemProblems;
use Illuminate\Http\Response;
use Throwable;

/**
 * Whether the system is well, for a service outside to watch (ADR 0084), as
 * nothing inside can tell when all of it is down. It says no more than that,
 * to anyone. Hosts restart the app on /up instead.
 */
class HealthController extends Controller
{
    public function __invoke(SystemProblems $problems): Response
    {
        $isWell = rescue(fn (): bool => $problems->areNone(), false, fn (Throwable $failure): bool => true);

        return response($isWell ? 'ok' : 'not ok', $isWell ? 200 : 503, ['Content-Type' => 'text/plain', 'Cache-Control' => 'no-store']);
    }
}

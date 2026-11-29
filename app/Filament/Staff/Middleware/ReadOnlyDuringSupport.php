<?php

declare(strict_types=1);

namespace App\Filament\Staff\Middleware;

use App\Domains\Organizations\Tenancy\CurrentSupportVisit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * During a platform admin's support visit, the database refuses every write
 * (ADR 0048): the request runs in a read-only transaction that is rolled
 * back afterwards. The permissions refuse changes already; this holds even
 * where a page forgot to ask.
 */
class ReadOnlyDuringSupport
{
    public function __construct(private CurrentSupportVisit $currentSupportVisit) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->currentSupportVisit->has()) {
            return $next($request);
        }

        DB::beginTransaction();

        try {
            DB::statement('SET TRANSACTION READ ONLY');

            return $next($request);
        } finally {
            DB::rollBack();
        }
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tells browsers how to treat every page (ADR 0088): never inside another
 * site's frame, where a click could be stolen, never guessing a file's type,
 * without passing the page's address on to other sites, and, once seen over
 * https, never over http again.
 */
class AddSecurityHeaders
{
    private const SECONDS_IN_A_YEAR = 31_536_000;

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'SAMEORIGIN');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'self'", replace: false);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        if ($request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age='.self::SECONDS_IN_A_YEAR);
        }

        return $response;
    }
}

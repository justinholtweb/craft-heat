<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Http\Probe;
use JustinHoltWeb\Heat\Measure\Meter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Measures a request from inside it, and hands the numbers back in a response header.
 *
 * This is the half of Heat that makes the other half worth anything. A load generator outside the
 * site can time a response; only something running *inside* the request can say that the 340ms was
 * 90ms of CPU, 180ms in the database across 131 queries, and 60ms blocked on something else — and
 * that decomposition is what turns "it got slow" into "you run out of workers, not cores".
 *
 * **Global, and first.** The plugin prepends this to the HTTP kernel's global middleware in
 * `boot()`, so it wraps every route group — site pages, action endpoints and the control panel —
 * and sees the final response after everything else has had its turn. Heat 5 started its meter in
 * the plugin's `init()` and added the header on `EVENT_AFTER_REQUEST`; this is the same pair of
 * moments in Laravel's terms.
 *
 * **The measurement starts late, and says so.** Laravel has booted every service provider, Craft
 * included, before the first global middleware runs. That prelude — from `LARAVEL_START` (or the
 * request's own start time when the front controller does not define it) to here — is charged to
 * CPU in full, which it very nearly is: parsing and autoloading, with no waiting in it. Quietly
 * omitting it would understate every request by the same amount.
 *
 * A request without a valid token pays for one header lookup and nothing else.
 */
final class MeasureRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = Probe::modeFrom($request->headers->get(Probe::HEADER));

        if ($mode === null) {
            return $next($request);
        }

        $meter = new Meter(self::preludeMs());

        if ($mode === Measurement::MODE_COMPOSITION) {
            $meter->profileDatabase();
        }

        try {
            $response = $next($request);
            $payload = json_encode(['mode' => $mode] + $meter->read());
        } finally {
            $meter->release();
        }

        if ($payload !== false) {
            $response->headers->set(Probe::METRICS_HEADER, base64_encode($payload));
        }

        return $response;
    }

    /** Milliseconds between the request reaching PHP and this middleware running. */
    private static function preludeMs(): float
    {
        $start = defined('LARAVEL_START') ? (float) constant('LARAVEL_START') : (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? 0);

        return $start > 0 ? max(0.0, (microtime(true) - $start) * 1000) : 0.0;
    }
}

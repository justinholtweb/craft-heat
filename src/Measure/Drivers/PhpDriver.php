<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure\Drivers;

use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Data\MeasurementRun;
use JustinHoltWeb\Heat\Measure\PassLog;
use JustinHoltWeb\Heat\Measure\Plan;
use Throwable;

/**
 * The built-in client: runs a {@see Plan} from inside PHP, with Laravel's HTTP client.
 *
 * Heat 5's PHP driver, ported step for step, so it executes the same plan `heat-load` executes and
 * reports in the same events, and one reader ({@see PassLog}) turns
 * either client's report into measurements. It is what runs when `heat-load` is not installed, and
 * it is entirely adequate for a site measured from its own command line. Its one structural weakness
 * is the reason the binary exists: run from a queue job on the web tier, it occupies one of the PHP
 * workers it is counting.
 *
 * Laravel's client rather than a bare Guzzle instance because it is the application's own — it
 * honours whatever the site configures globally for outgoing requests, and `Http::fake()` lets the
 * whole pass be tested against recorded responses without a server.
 *
 * Everything the plan specifies is obeyed as `heat-load` obeys it: one request at a time, URLs
 * round-robin across warm-up and samples with one shared index, warm-ups sent with the timing token
 * and never counted as samples, redirects never followed, and the budget checked before every
 * request — warm-ups and sign-in included — stopping the whole pass, not just the phase.
 */
final class PhpDriver implements Driver
{
    private float $startedAt = 0.0;

    private int $requests = 0;

    private int $failures = 0;

    /** @var array<string, int> */
    private array $failureReasons = [];

    public function name(): string
    {
        return MeasurementRun::CLIENT_PHP;
    }

    public function run(Plan $plan, callable $emit): void
    {
        $this->startedAt = microtime(true);
        $this->requests = 0;
        $this->failures = 0;
        $this->failureReasons = [];

        $limits = $plan->limits;

        $emit([
            'type' => 'start',
            'planId' => $plan->id,
            'heatLoad' => null,
            'startedAt' => new \DateTimeImmutable()->format(DATE_ATOM),
        ]);

        try {
            foreach ($plan->phases as $phase) {
                $scenario = $phase['scenario'];
                $urls = $phase['urls'];
                $headers = self::stringMap($phase['headers']);
                $jar = null;

                if ($urls === []) {
                    continue;
                }

                if (! empty($phase['session'])) {
                    $jar = new CookieJar;
                    $skip = $this->signIn($plan, $jar, $scenario, $phase['session'], $limits, $emit);

                    if ($skip !== null) {
                        $emit(['type' => 'skip', 'scenario' => $scenario, 'reason' => $skip]);

                        continue;
                    }
                }

                $index = 0;
                $runs = [
                    [Measurement::MODE_TIMING, $phase['warmup'], true],
                    [Measurement::MODE_TIMING, $phase['timingSamples'], false],
                    [Measurement::MODE_COMPOSITION, $phase['compositionSamples'], false],
                ];

                foreach ($runs as [$mode, $count, $warmup]) {
                    for ($i = 0; $i < $count; $i++) {
                        $this->guard($limits, $emit);

                        $url = $urls[$index++ % count($urls)];
                        $emit($this->sample($plan, $scenario, $mode, $url, $warmup, $jar, [$plan->probeHeader => $plan->tokens[$mode]] + $headers));
                    }
                }
            }
        } catch (BudgetSpent) {
            // The stop event has already gone out; all that is left is the summary.
        }

        $emit([
            'type' => 'end',
            'requests' => $this->requests,
            'failures' => $this->failures,
            'failureReasons' => (object) $this->failureReasons,
            'durationSeconds' => round(microtime(true) - $this->startedAt, 3),
        ]);
    }

    /**
     * Resolves an RFC 6901 JSON Pointer (`/csrfTokenValue`, `/isGuest`) against decoded JSON.
     *
     * @return array{0: bool, 1: mixed} Whether it resolved, and to what.
     */
    public static function pointer(mixed $document, string $pointer): array
    {
        if ($pointer === '') {
            return [true, $document];
        }

        if (! str_starts_with($pointer, '/')) {
            return [false, null];
        }

        $value = $document;

        foreach (explode('/', substr($pointer, 1)) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], $token);

            if (! is_array($value) || ! array_key_exists($token, $value)) {
                return [false, null];
            }

            $value = $value[$token];
        }

        return [true, $value];
    }

    /**
     * Signs the throwaway account in, following the plan's `session` block exactly: fetch a CSRF
     * token, post the login form, then always ask the site who it thinks we are. Returns why the
     * phase must be skipped — a short clause for Heat to put in its own sentence — or null.
     *
     * @param  array<string, mixed>  $session
     * @param  array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float, abortAfterRequests: int}  $limits
     */
    private function signIn(Plan $plan, CookieJar $jar, string $scenario, array $session, array $limits, callable $emit): ?string
    {
        $csrf = (array) ($session['csrf'] ?? []);
        $login = (array) ($session['login'] ?? []);
        $verify = (array) ($session['verify'] ?? []);

        // --- The CSRF token, and the session it is tied to ---------------------------------------
        $this->guard($limits, $emit);
        [$response, $error] = $this->send($plan, $jar, 'GET', (string) ($csrf['url'] ?? ''), self::stringMap($csrf['headers'] ?? []), [], $scenario, 'csrf', $emit);

        if ($response === null) {
            return sprintf('could not reach the sign-in page (%s)', $error);
        }

        if (($csrf['source'] ?? 'json') === 'cookie') {
            $cookie = $jar->getCookieByName((string) ($csrf['pointer'] ?? ''));
            $token = $cookie !== null && $cookie->getValue() !== null ? urldecode((string) $cookie->getValue()) : null;
        } else {
            [$found, $value] = self::pointer($response->json(), (string) ($csrf['pointer'] ?? ''));
            $token = $found && is_string($value) ? $value : null;
        }

        if ($token === null || $token === '') {
            return sprintf('the site gave no CSRF token to sign in with (HTTP %d)', $response->status());
        }

        // --- The ordinary login action -------------------------------------------------------------
        $this->guard($limits, $emit);
        $substitute = static fn (string $value): string => str_replace('{csrf}', $token, $value);

        [$response, $error] = $this->send(
            $plan,
            $jar,
            strtoupper((string) ($login['method'] ?? 'POST')),
            (string) ($login['url'] ?? ''),
            array_map($substitute, self::stringMap($login['headers'] ?? [])),
            array_map($substitute, self::stringMap($login['form'] ?? [])),
            $scenario,
            'login',
            $emit,
        );

        if ($response === null) {
            return sprintf('the throwaway account could not sign in (%s)', $error);
        }

        $loginStatus = $response->status();

        // --- Asking the site who it thinks we are --------------------------------------------------
        $this->guard($limits, $emit);
        [$check] = $this->send($plan, $jar, 'GET', (string) ($verify['url'] ?? ''), self::stringMap($verify['headers'] ?? []), [], $scenario, 'verify', $emit);

        if ($check !== null) {
            [$found, $value] = self::pointer($check->json(), (string) ($verify['pointer'] ?? ''));

            if ($found && $value === ($verify['equals'] ?? null)) {
                return null;
            }
        }

        return sprintf('the throwaway account could not sign in (login returned %d)', $loginStatus);
    }

    /**
     * One sign-in request, reported as a `session` event.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, string>  $form
     * @return array{0: Response|null, 1: string|null}
     */
    private function send(Plan $plan, CookieJar $jar, string $method, string $url, array $headers, array $form, string $scenario, string $step, callable $emit): array
    {
        $startedAt = microtime(true);
        $response = null;
        $error = null;

        try {
            $request = $this->client($plan, $jar)->withHeaders($headers);
            $response = $method === 'POST' ? $request->asForm()->post($url, $form) : $request->send($method, $url);
        } catch (Throwable $e) {
            $error = self::describe($e);
        }

        $this->requests++;

        $emit([
            'type' => 'session',
            'scenario' => $scenario,
            'step' => $step,
            'status' => $response?->status() ?? 0,
            'clientMs' => round((microtime(true) - $startedAt) * 1000, 3),
            'error' => $error,
        ]);

        return [$response, $error];
    }

    /**
     * One measured (or warm-up) request.
     *
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function sample(Plan $plan, string $scenario, string $mode, string $url, bool $warmup, ?CookieJar $jar, array $headers): array
    {
        $startedAt = microtime(true);
        $this->requests++;

        try {
            $response = $this->client($plan, $jar)->withHeaders($headers)->get($url);
        } catch (Throwable $e) {
            $error = self::describe($e);
            $this->recordFailure($error);

            return [
                'type' => 'sample',
                'scenario' => $scenario,
                'mode' => $mode,
                'url' => $url,
                'status' => 0,
                'clientMs' => round((microtime(true) - $startedAt) * 1000, 3),
                'metrics' => null,
                'warmup' => $warmup,
                'error' => $error,
                'trace' => null,
            ];
        }

        $clientMs = (microtime(true) - $startedAt) * 1000;
        $status = $response->status();

        if ($status < 200 || $status >= 400) {
            $this->recordFailure(sprintf('HTTP %d', $status));
        }

        $metrics = $response->header($plan->metricsHeader);

        return [
            'type' => 'sample',
            'scenario' => $scenario,
            'mode' => $mode,
            'url' => $url,
            'status' => $status,
            'clientMs' => round($clientMs, 3),
            'metrics' => $metrics !== '' ? $metrics : null,
            'warmup' => $warmup,
            'error' => null,
            'trace' => null,
        ];
    }

    private function client(Plan $plan, ?CookieJar $jar): PendingRequest
    {
        $client = $plan->client;

        $options = [
            'allow_redirects' => false,
            'verify' => (bool) $client['verifyTls'],
            'connect_timeout' => (float) $client['connectTimeoutSeconds'],
            'timeout' => (float) $client['timeoutSeconds'],
        ];

        if ($jar !== null) {
            $options['cookies'] = $jar;
        }

        return Http::withOptions($options)
            ->withUserAgent($client['userAgent'])
            ->withHeaders(self::stringMap($client['headers']));
    }

    /**
     * Whether the pass has spent its budget, in requests, seconds or patience — the same three
     * limits, in the same order, as `heat-load`. Throws once the `stop` event has gone out.
     *
     * @param  array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float, abortAfterRequests: int}  $limits
     */
    private function guard(array $limits, callable $emit): void
    {
        $reason = null;

        if ($this->requests >= $limits['maxRequests']) {
            $reason = 'maxRequests';
        } elseif (microtime(true) - $this->startedAt >= $limits['maxRunSeconds']) {
            $reason = 'maxRunSeconds';
        } elseif ($this->requests >= $limits['abortAfterRequests'] && ($this->failures / $this->requests) > $limits['abortErrorRate']) {
            $reason = 'errorRate';
        }

        if ($reason === null) {
            return;
        }

        $emit([
            'type' => 'stop',
            'reason' => $reason,
            'message' => sprintf('Stopped after %d requests (%s).', $this->requests, $reason),
        ]);

        throw new BudgetSpent;
    }

    private function recordFailure(string $reason): void
    {
        $this->failures++;
        $this->failureReasons[$reason] = ($this->failureReasons[$reason] ?? 0) + 1;
    }

    /**
     * A failure reason short enough to tally and specific enough to act on.
     *
     * HTTP client exception messages carry the full request and a stack of context; a hundred of them
     * would bury the report. The first line is where the actual cause lives — "cURL error 60: SSL
     * certificate problem" — and that is the part somebody can fix.
     */
    public static function describe(Throwable $e): string
    {
        $message = trim(explode("\n", str_replace("\r\n", "\n", $e->getMessage()))[0]);

        return mb_substr($message, 0, 160);
    }

    /**
     * @return array<string, string>
     */
    private static function stringMap(mixed $map): array
    {
        $result = [];

        foreach ((array) $map as $key => $value) {
            $result[(string) $key] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        }

        return $result;
    }
}

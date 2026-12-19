<?php

namespace justinholtweb\heat\measure\drivers;

use Craft;
use DateTimeImmutable;
use DateTimeInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\RequestOptions;
use justinholtweb\heat\measure\Plan;
use justinholtweb\heat\models\Measurement;
use justinholtweb\heat\models\MeasurementRun;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * The built-in client: runs a plan with Guzzle, inside PHP.
 *
 * Always available, which is its whole case. It has one honest weakness, and the run says so when
 * it is used: started from a queue job on the web runner, it occupies one of the PHP workers the
 * pass is trying to count. For a few dozen sequential requests that is a small distortion rather
 * than a wrong answer, but `heat-load` does not have it.
 *
 * It follows the same rules `heat-load` does — one request at a time, URLs round-robin across
 * warmup and samples with one shared index, the same three limits checked before every request,
 * redirects never followed — and reports through the same events, so a response measured here and
 * the same response measured by the binary become the same {@see Measurement}.
 */
final class PhpDriver implements Driver
{
    private float $startedAt = 0.0;
    private int $requests = 0;
    private int $failures = 0;

    /** @var array<string, int> */
    private array $failureReasons = [];

    /**
     * @param callable|null $handler A Guzzle handler, injected in tests in place of the network.
     */
    public function __construct(private readonly mixed $handler = null)
    {
    }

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

        $client = self::clientFor($plan, $this->handler);
        $limits = $plan->limits();
        $probeHeader = (string)$plan->data['probeHeader'];
        $metricsHeader = (string)$plan->data['metricsHeader'];

        $emit([
            'type' => 'start',
            'planId' => $plan->id(),
            'heatLoad' => null,
            'startedAt' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ]);

        try {
            foreach ($plan->phases() as $phase) {
                $scenario = (string)$phase['scenario'];
                $urls = array_values((array)$phase['urls']);
                $headers = self::stringMap($phase['headers'] ?? []);
                $jar = null;

                if ($urls === []) {
                    continue;
                }

                if (!empty($phase['session'])) {
                    $jar = new CookieJar();
                    $skip = $this->signIn($client, $jar, $scenario, (array)$phase['session'], $limits, $emit);

                    if ($skip !== null) {
                        $emit(['type' => 'skip', 'scenario' => $scenario, 'reason' => $skip]);

                        continue;
                    }
                }

                $index = 0;
                $runs = [
                    [Measurement::MODE_TIMING, (int)$phase['warmup'], true],
                    [Measurement::MODE_TIMING, (int)$phase['timingSamples'], false],
                    [Measurement::MODE_COMPOSITION, (int)$phase['compositionSamples'], false],
                ];

                foreach ($runs as [$mode, $count, $warmup]) {
                    for ($i = 0; $i < $count; $i++) {
                        $this->guard($limits, $emit);

                        $url = (string)$urls[$index++ % count($urls)];
                        $emit($this->sample($client, $scenario, $mode, $url, $warmup, $jar, [$probeHeader => $plan->token($mode)] + $headers, $metricsHeader));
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
            'failureReasons' => (object)$this->failureReasons,
            'durationSeconds' => round(microtime(true) - $this->startedAt, 3),
        ]);
    }

    /**
     * The Guzzle client the plan describes.
     *
     * Through `Craft::createGuzzleClient()` on a real site, as the pass has always been, so the
     * site's own `config/guzzle.php` — a proxy it needs to reach itself, say — still applies. The
     * plan's options are passed last and win.
     */
    public static function clientFor(Plan $plan, ?callable $handler = null): Client
    {
        $options = $plan->clientOptions();

        $config = [
            RequestOptions::TIMEOUT => (float)($options['timeoutSeconds'] ?? 30),
            RequestOptions::CONNECT_TIMEOUT => (float)($options['connectTimeoutSeconds'] ?? 10),
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::VERIFY => (bool)($options['verifyTls'] ?? true),
            RequestOptions::HEADERS => ['User-Agent' => (string)($options['userAgent'] ?? 'Heat')]
                + self::stringMap($options['headers'] ?? []),
        ];

        if ($handler !== null) {
            return new Client(['handler' => $handler] + $config);
        }

        return Craft::$app !== null ? Craft::createGuzzleClient($config) : new Client($config);
    }

    /**
     * Resolves a JSON Pointer (RFC 6901) against decoded JSON.
     *
     * @param mixed $document
     * @return array{0: bool, 1: mixed} Whether the pointer resolved, and the value it found.
     */
    public static function pointer(mixed $document, string $pointer): array
    {
        if ($pointer === '') {
            return [true, $document];
        }

        if (!str_starts_with($pointer, '/')) {
            return [false, null];
        }

        $value = $document;

        foreach (explode('/', substr($pointer, 1)) as $token) {
            $token = str_replace(['~1', '~0'], ['/', '~'], $token);

            if (!is_array($value) || !array_key_exists($token, $value)) {
                return [false, null];
            }

            $value = $value[$token];
        }

        return [true, $value];
    }

    /**
     * Signs in as the plan's throwaway account. Returns null on success, or why it did not work.
     *
     * @param array<string, mixed> $session
     * @param array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float, abortAfterRequests: int} $limits
     * @param callable(array<string, mixed>): void $emit
     */
    private function signIn(Client $client, CookieJar $jar, string $scenario, array $session, array $limits, callable $emit): ?string
    {
        $csrf = (array)($session['csrf'] ?? []);
        $login = (array)($session['login'] ?? []);
        $verify = (array)($session['verify'] ?? []);

        // --- The CSRF token, which also sets the cookie it is tied to ---------------------------
        $this->guard($limits, $emit);
        [$response, $error] = $this->send($client, 'GET', (string)$csrf['url'], [
            RequestOptions::COOKIES => $jar,
            RequestOptions::HEADERS => self::stringMap($csrf['headers'] ?? []),
        ], $scenario, 'csrf', $emit);

        if ($response === null) {
            return sprintf('could not reach the sign-in page (%s)', $error);
        }

        $token = null;

        if (($csrf['source'] ?? Plan::CSRF_SOURCE_JSON) === Plan::CSRF_SOURCE_COOKIE) {
            $cookie = $jar->getCookieByName((string)$csrf['pointer']);
            $token = $cookie !== null ? urldecode((string)$cookie->getValue()) : null;
        } else {
            [$found, $value] = self::pointer(json_decode((string)$response->getBody(), true), (string)$csrf['pointer']);
            $token = $found && is_string($value) ? $value : null;
        }

        if ($token === null || $token === '') {
            return sprintf('the site gave no CSRF token to sign in with (HTTP %d)', $response->getStatusCode());
        }

        // --- The ordinary login action --------------------------------------------------------
        $this->guard($limits, $emit);
        $substitute = static fn(string $value): string => str_replace(Plan::CSRF_PLACEHOLDER, $token, $value);

        [$response, $error] = $this->send($client, strtoupper((string)($login['method'] ?? 'POST')), (string)$login['url'], [
            RequestOptions::COOKIES => $jar,
            RequestOptions::HEADERS => array_map($substitute, self::stringMap($login['headers'] ?? [])),
            RequestOptions::FORM_PARAMS => array_map($substitute, self::stringMap($login['form'] ?? [])),
        ], $scenario, 'login', $emit);

        if ($response === null) {
            return sprintf('the throwaway account could not sign in (%s)', $error);
        }

        $loginStatus = $response->getStatusCode();

        // --- Asking the site who it thinks we are ----------------------------------------------
        $this->guard($limits, $emit);
        [$check] = $this->send($client, 'GET', (string)$verify['url'], [
            RequestOptions::COOKIES => $jar,
            RequestOptions::HEADERS => self::stringMap($verify['headers'] ?? []),
        ], $scenario, 'verify', $emit);

        if ($check !== null) {
            [$found, $value] = self::pointer(json_decode((string)$check->getBody(), true), (string)$verify['pointer']);

            if ($found && $value === ($verify['equals'] ?? null)) {
                return null;
            }
        }

        return sprintf('the throwaway account could not sign in (login returned %d)', $loginStatus);
    }

    /**
     * One sign-in request, reported as a `session` event.
     *
     * @param array<string, mixed> $options
     * @param callable(array<string, mixed>): void $emit
     * @return array{0: ResponseInterface|null, 1: string|null}
     */
    private function send(Client $client, string $method, string $url, array $options, string $scenario, string $step, callable $emit): array
    {
        $startedAt = microtime(true);
        $response = null;
        $error = null;

        try {
            $response = $client->request($method, $url, $options);
        } catch (Throwable $e) {
            $error = self::describe($e);
        }

        $this->requests++;

        $emit([
            'type' => 'session',
            'scenario' => $scenario,
            'step' => $step,
            'status' => $response?->getStatusCode() ?? 0,
            'clientMs' => round((microtime(true) - $startedAt) * 1000, 3),
            'error' => $error,
        ]);

        return [$response, $error];
    }

    /**
     * One measured (or warmup) request, as a `sample` event.
     *
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function sample(
        Client $client,
        string $scenario,
        string $mode,
        string $url,
        bool $warmup,
        ?CookieJar $jar,
        array $headers,
        string $metricsHeader,
    ): array {
        $options = [RequestOptions::HEADERS => $headers];

        if ($jar !== null) {
            $options[RequestOptions::COOKIES] = $jar;
        }

        $startedAt = microtime(true);
        $this->requests++;

        try {
            $response = $client->get($url, $options);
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
        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 400) {
            $this->recordFailure(sprintf('HTTP %d', $status));
        }

        $metrics = $response->getHeaderLine($metricsHeader);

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

    /**
     * Stops the run, with a `stop` event, once it has spent its budget in requests, seconds or
     * patience. Checked before every request, sign-in and warmup included.
     *
     * @param array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float, abortAfterRequests: int} $limits
     * @param callable(array<string, mixed>): void $emit
     * @throws BudgetSpent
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

        throw new BudgetSpent();
    }

    private function recordFailure(string $reason): void
    {
        $this->failures++;
        $this->failureReasons[$reason] = ($this->failureReasons[$reason] ?? 0) + 1;
    }

    /**
     * A failure reason short enough to tally and specific enough to act on.
     *
     * Guzzle's exception messages carry the full request, the full response body and a stack of
     * context; a hundred of them would bury the report. The first line is where the actual cause
     * lives — "cURL error 60: SSL certificate problem" — and that is the part somebody can fix.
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

        foreach ((array)$map as $key => $value) {
            $result[(string)$key] = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
        }

        return $result;
    }
}

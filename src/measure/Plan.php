<?php

namespace justinholtweb\heat\measure;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Everything a client needs to run a measurement pass, and nothing it needs to decide.
 *
 * The split is deliberate. What to request, in what order, how many times, with which signed
 * tokens and as which throwaway account is all decided here, in PHP, where the site's own pages,
 * security key and users live. A client — the built-in Guzzle one or the `heat-load` binary —
 * only executes the list and reports what came back. That is what lets the binary run from
 * another machine entirely without knowing anything about Craft, and what keeps the two clients
 * producing the same measurements: they are reading the same instructions.
 *
 * The format is version 1 of the protocol documented in `loadgen/PROTOCOL.md`. It holds probe
 * tokens and a short-lived password, which is why it travels over stdin when spawned locally and
 * is written with mode 0600 when exported.
 */
final class Plan
{
    public const VERSION = 1;

    /** Most seconds an exported plan may stay valid. Long enough to copy a file, short enough not to matter. */
    public const MAX_TTL_SECONDS = 3600;

    /** The pass gives up after this many requests if the error rate is already past the threshold. */
    public const ABORT_AFTER_REQUESTS = 10;

    public const CSRF_SOURCE_JSON = 'json';
    public const CSRF_SOURCE_COOKIE = 'cookie';

    /** Placeholder substituted with the CSRF token in a session's login form and headers. */
    public const CSRF_PLACEHOLDER = '{csrf}';

    /**
     * @param array<string, mixed> $data The plan, exactly as it is serialised.
     */
    public function __construct(public readonly array $data)
    {
    }

    /**
     * Assembles a plan.
     *
     * @param array{timing: string, composition: string} $tokens One signed token per mode.
     * @param array<string, mixed> $client
     * @param array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float} $limits
     * @param list<array<string, mixed>> $phases In the order they run; the floor first.
     */
    public static function build(
        string $id,
        string $generator,
        DateTimeInterface $createdAt,
        int $ttlSeconds,
        string $environment,
        string $probeHeader,
        string $metricsHeader,
        array $tokens,
        array $client,
        array $limits,
        array $phases,
    ): self {
        $created = DateTimeImmutable::createFromInterface($createdAt)->setTimezone(new DateTimeZone('UTC'));
        $expires = $created->modify(sprintf('+%d seconds', max(1, $ttlSeconds)));

        return new self([
            'version' => self::VERSION,
            'id' => $id,
            'generator' => $generator,
            'createdAt' => self::date($created),
            'expiresAt' => self::date($expires),
            'environment' => $environment,
            'probeHeader' => $probeHeader,
            'metricsHeader' => $metricsHeader,
            'tokens' => [
                'timing' => $tokens['timing'],
                'composition' => $tokens['composition'],
            ],
            'client' => $client,
            'limits' => [
                'maxRequests' => (int)$limits['maxRequests'],
                'maxRunSeconds' => (int)$limits['maxRunSeconds'],
                'abortErrorRate' => (float)$limits['abortErrorRate'],
                'abortAfterRequests' => self::ABORT_AFTER_REQUESTS,
            ],
            'phases' => array_values($phases),
        ]);
    }

    /**
     * How the client should behave. Redirects are never followed: a redirect is a different page,
     * usually a far cheaper one, and following it would measure the wrong thing.
     *
     * @return array<string, mixed>
     */
    public static function client(string $userAgent, bool $verifyTls): array
    {
        return [
            'userAgent' => $userAgent,
            // Nothing Heat requests should ever be written into a shared cache as though a visitor
            // had asked for it.
            'headers' => ['Cache-Control' => 'no-store'],
            'timeoutSeconds' => 30,
            'connectTimeoutSeconds' => 10,
            'verifyTls' => $verifyTls,
            'followRedirects' => false,
        ];
    }

    /**
     * One scenario's worth of requests.
     *
     * @param list<string> $urls Requested round-robin, warmup and samples sharing one index.
     * @param array<string, string> $headers
     * @param array<string, mixed>|null $session Sign-in steps to run before the phase.
     * @return array<string, mixed>
     */
    public static function phase(
        string $scenario,
        array $urls,
        array $headers,
        int $warmup,
        int $timingSamples,
        int $compositionSamples,
        ?array $session = null,
    ): array {
        return [
            'scenario' => $scenario,
            'urls' => array_values($urls),
            // An empty PHP array encodes as `[]`; the protocol wants an object.
            'headers' => (object)$headers,
            'warmup' => max(0, $warmup),
            'timingSamples' => max(0, $timingSamples),
            'compositionSamples' => max(0, $compositionSamples),
            'session' => $session,
        ];
    }

    /**
     * How to sign a throwaway account in through Craft 5's ordinary login action.
     *
     * Three steps, as {@see \justinholtweb\heat\services\Measure} has always done it: ask the
     * session-info endpoint for a CSRF token (which also sets the CSRF cookie the token is tied
     * to), post the login form with it, then ask session-info again who the site thinks we are.
     * The last step is the one that decides — Craft's JSON login response has changed shape between
     * versions and carries no field that reliably means "signed in".
     *
     * @return array<string, mixed>
     */
    public static function craftSession(string $baseUrl, string $sessionInfoPath, string $username, string $password, string $csrfTokenName): array
    {
        $info = $baseUrl . $sessionInfoPath;
        // session-info refuses outright — with a 400, not a redirect — unless the caller says it
        // accepts JSON.
        $json = ['Accept' => 'application/json'];

        return [
            'csrf' => [
                'url' => $info,
                'headers' => $json,
                'source' => self::CSRF_SOURCE_JSON,
                'pointer' => '/csrfTokenValue',
            ],
            'login' => [
                'url' => $baseUrl . 'actions/users/login',
                'method' => 'POST',
                'headers' => $json + ['X-Requested-With' => 'XMLHttpRequest'],
                'form' => [
                    'loginName' => $username,
                    'password' => $password,
                    $csrfTokenName => self::CSRF_PLACEHOLDER,
                ],
            ],
            'verify' => [
                'url' => $info,
                'headers' => $json,
                'pointer' => '/isGuest',
                'equals' => false,
            ],
        ];
    }

    /**
     * Timing samples for the floor phase: half the usual, never fewer than three. A bare request
     * varies little, and the pass has better things to spend its budget on.
     */
    public static function floorTimingSamples(int $samplesPerScenario): int
    {
        return max(3, (int)ceil($samplesPerScenario / 2));
    }

    /**
     * Composition samples for a phase: half its timing samples, at least one. Query counts barely
     * vary between identical requests, so fewer are needed.
     */
    public static function compositionSamples(int $timingSamples): int
    {
        return max(1, (int)ceil($timingSamples / 2));
    }

    public function id(): string
    {
        return (string)$this->data['id'];
    }

    public function expiresAt(): DateTimeImmutable
    {
        return new DateTimeImmutable((string)$this->data['expiresAt']);
    }

    public function isExpired(?DateTimeInterface $now = null): bool
    {
        return $this->expiresAt() <= ($now ?? new DateTimeImmutable());
    }

    /** @return list<array<string, mixed>> */
    public function phases(): array
    {
        return array_values((array)$this->data['phases']);
    }

    /** @return array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float, abortAfterRequests: int} */
    public function limits(): array
    {
        $limits = (array)$this->data['limits'];

        return [
            'maxRequests' => (int)$limits['maxRequests'],
            'maxRunSeconds' => (int)$limits['maxRunSeconds'],
            'abortErrorRate' => (float)$limits['abortErrorRate'],
            'abortAfterRequests' => (int)$limits['abortAfterRequests'],
        ];
    }

    public function token(string $mode): string
    {
        return (string)($this->data['tokens'][$mode] ?? '');
    }

    /** @return array<string, mixed> */
    public function clientOptions(): array
    {
        return (array)$this->data['client'];
    }

    public function toJson(bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

        return json_encode($this->data, $pretty ? $flags | JSON_PRETTY_PRINT : $flags);
    }

    private static function date(DateTimeInterface $date): string
    {
        return $date->format('Y-m-d\TH:i:s\Z');
    }
}

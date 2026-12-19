<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use JustinHoltWeb\Heat\Http\Probe;

/**
 * Everything a client needs to run the HTTP half of a measurement pass, and nothing it could decide
 * for itself.
 *
 * This is version 1 of the plan `heat-load` reads (see the protocol in Heat's README and the
 * Craft 5 repo's `loadgen/PROTOCOL.md`). The split is the design: PHP decides — which pages, which
 * tokens, which throwaway account, how many samples, when to give up — and the client only executes.
 * The built-in PHP client executes the very same plan, so the two can only differ in how they send
 * requests, never in what they send.
 *
 * A plan holds short-lived secrets: two probe tokens and the throwaway account's password. It is
 * passed to a local `heat-load` on stdin and never on the command line, and an exported one is
 * written with mode 0600 and a warning.
 */
final class Plan
{
    public const int VERSION = 1;

    /** The scenario key of the phase that prices a bare Craft request. Not a Presets scenario. */
    public const string SCENARIO_FLOOR = 'floor';

    /** How many requests in before the error-rate limit applies, as Heat 5's pass did. */
    public const int ABORT_AFTER_REQUESTS = 10;

    /**
     * @param  array{timing: string, composition: string}  $tokens
     * @param  array{userAgent: string, headers: array<string, string>, timeoutSeconds: int, connectTimeoutSeconds: int, verifyTls: bool, followRedirects: bool}  $client
     * @param  array{maxRequests: int, maxRunSeconds: int, abortErrorRate: float, abortAfterRequests: int}  $limits
     * @param  list<array{scenario: string, urls: list<string>, headers: array<string, string>, warmup: int, timingSamples: int, compositionSamples: int, session: array<string, mixed>|null}>  $phases
     * @param  TestUser|null  $account  The throwaway account the `user` phase signs in as. Not serialised.
     * @param  list<string>  $skipped  Scenarios the plan could not include, and why. Not serialised.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $generator,
        public readonly DateTimeImmutable $createdAt,
        public readonly DateTimeImmutable $expiresAt,
        public readonly string $environment,
        public readonly array $tokens,
        public readonly array $client,
        public readonly array $limits,
        public readonly array $phases,
        public readonly ?TestUser $account = null,
        public readonly array $skipped = [],
        public readonly string $probeHeader = Probe::HEADER,
        public readonly string $metricsHeader = Probe::METRICS_HEADER,
    ) {}

    public static function newId(): string
    {
        return bin2hex(random_bytes(8));
    }

    public function hasPhase(string $scenario): bool
    {
        foreach ($this->phases as $phase) {
            if ($phase['scenario'] === $scenario) {
                return true;
            }
        }

        return false;
    }

    public function isExpired(?DateTimeInterface $now = null): bool
    {
        return ($now ?? new DateTimeImmutable)->getTimestamp() >= $this->expiresAt->getTimestamp();
    }

    /**
     * The plan as `heat-load` reads it.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'id' => $this->id,
            'generator' => $this->generator,
            'createdAt' => self::iso($this->createdAt),
            'expiresAt' => self::iso($this->expiresAt),
            'environment' => $this->environment,
            'probeHeader' => $this->probeHeader,
            'metricsHeader' => $this->metricsHeader,
            'tokens' => $this->tokens,
            'client' => $this->client,
            'limits' => $this->limits,
            'phases' => array_map(
                static fn (array $phase): array => ['headers' => self::map($phase['headers'])] + $phase,
                $this->phases,
            ),
        ];
    }

    /**
     * An empty header map as a JSON object rather than PHP's empty array, which encodes as `[]` and
     * which a strictly typed client is right to refuse.
     *
     * @param  array<string, string>  $map
     * @return array<string, string>|object
     */
    private static function map(array $map): array|object
    {
        return $map === [] ? new \stdClass : $map;
    }

    public function toJson(int $flags = 0): string
    {
        return (string) json_encode($this->toArray(), $flags | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function iso(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}

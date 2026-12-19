<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Data;

use JustinHoltWeb\Heat\Measure\Aggregate;

/**
 * One request, measured.
 *
 * Deliberately a record of a single sample rather than a running average: aggregation happens later
 * and separately ({@see Aggregate}), because the interesting part of a
 * measurement pass is usually the spread. Forty requests averaging 210ms is a fact; forty requests
 * where thirty-eight took 80ms and two took 2.6 seconds is a different fact entirely, and an
 * aggregate computed on the way in throws that away before anyone can see it.
 */
final class Measurement
{
    /** Wall, CPU and memory, taken with database profiling off so the profiler cannot inflate them. */
    public const MODE_TIMING = 'timing';

    /** Query count and database time, taken with profiling on. */
    public const MODE_COMPOSITION = 'composition';

    /**
     * @param  string  $scenario  Scenario key this sample belongs to.
     * @param  string  $mode  One of the MODE_* constants.
     * @param  string  $url  What was requested.
     * @param  int  $status  HTTP status, or 0 when the request never completed.
     * @param  float  $wallMs  Server-side wall time, as reported by the instrumentation.
     * @param  float  $clientMs  What the client saw, including network. Only useful as a sanity check.
     * @param  float  $cpuMs  Process CPU time consumed by the request.
     * @param  float  $dbMs  Time inside the database driver.
     * @param  int  $queries  Statements executed.
     * @param  float  $memoryMb  Peak memory.
     * @param  bool  $servedByProxy  True when nothing on the origin ran — a cache in front answered it.
     * @param  string|null  $error  Why this sample is unusable, if it is.
     */
    public function __construct(
        public readonly string $scenario,
        public readonly string $mode,
        public readonly string $url,
        public readonly int $status = 0,
        public readonly float $wallMs = 0.0,
        public readonly float $clientMs = 0.0,
        public readonly float $cpuMs = 0.0,
        public readonly float $dbMs = 0.0,
        public readonly int $queries = 0,
        public readonly float $memoryMb = 0.0,
        public readonly bool $servedByProxy = false,
        public readonly ?string $error = null,
    ) {}

    /**
     * Whether this sample can be used.
     *
     * A 404 or a 500 is not a slow page, it is a different page — usually a much cheaper one — so
     * counting it would quietly report that the site got faster under load.
     */
    public function isUsable(): bool
    {
        return $this->error === null && $this->status >= 200 && $this->status < 400;
    }

    /**
     * Builds a sample from an instrumented response.
     *
     * A missing metrics header on an otherwise fine response is not a failure — it is the single
     * most informative outcome a measurement pass can have. It means PHP never ran: a reverse proxy,
     * a static cache or a CDN edge answered, the origin was not involved, and the request cost the
     * server nothing at all.
     *
     * @param  array<string, mixed>|null  $metrics  Decoded X-Heat-Metrics payload, or null if absent.
     */
    public static function fromResponse(
        string $scenario,
        string $mode,
        string $url,
        int $status,
        float $clientMs,
        ?array $metrics,
    ): self {
        if ($metrics === null) {
            return new self(
                scenario: $scenario,
                mode: $mode,
                url: $url,
                status: $status,
                wallMs: $clientMs,
                clientMs: $clientMs,
                servedByProxy: true,
            );
        }

        return new self(
            scenario: $scenario,
            mode: $mode,
            url: $url,
            status: $status,
            wallMs: (float) ($metrics['wallMs'] ?? 0),
            clientMs: $clientMs,
            cpuMs: (float) ($metrics['cpuMs'] ?? 0),
            dbMs: (float) ($metrics['dbMs'] ?? 0),
            queries: (int) ($metrics['queries'] ?? 0),
            memoryMb: (float) ($metrics['memoryMb'] ?? 0),
        );
    }

    /**
     * Decodes the raw `X-Heat-Metrics` header value: base64 of a JSON object.
     *
     * The one place the header is read, whichever client received it. `heat-load` passes the value
     * through untouched for exactly this reason — a second decoder in another language would be a
     * second chance to disagree about what a request cost.
     *
     * @return array<string, mixed>|null Null when the header is absent or unreadable, which
     *                                   {@see fromResponse()} reads as "nothing on the origin ran".
     */
    public static function decodeMetrics(?string $header): ?array
    {
        if ($header === null || $header === '') {
            return null;
        }

        $decoded = json_decode((string) base64_decode($header, true), true);

        return is_array($decoded) ? $decoded : null;
    }

    public static function failed(string $scenario, string $mode, string $url, string $error, int $status = 0): self
    {
        return new self(
            scenario: $scenario,
            mode: $mode,
            url: $url,
            status: $status,
            error: $error,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'scenario' => $this->scenario,
            'mode' => $this->mode,
            'url' => $this->url,
            'status' => $this->status,
            'wallMs' => $this->wallMs,
            'clientMs' => $this->clientMs,
            'cpuMs' => $this->cpuMs,
            'dbMs' => $this->dbMs,
            'queries' => $this->queries,
            'memoryMb' => $this->memoryMb,
            'servedByProxy' => $this->servedByProxy,
            'error' => $this->error,
        ];
    }
}

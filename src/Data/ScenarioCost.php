<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Data;

/**
 * What one request of one kind actually costs the server.
 *
 * This is the unit Heat measures and the unit it extrapolates from. Everything downstream — the
 * bottleneck ranking, the projection ladder, the verdict — is arithmetic over a handful of these,
 * which is why the split between wall, database and external time is load-bearing rather than
 * decorative:
 *
 *   - **wall** is how long a PHP worker is occupied. It sets the worker-pool ceiling.
 *   - **db** is time spent waiting on the database. It sets the database ceiling, and it is *not*
 *     CPU on the web tier, so counting it as such would make a query-heavy site look CPU-bound.
 *   - **external** is time spent blocked on somebody else's server — a payment API, a CDN purge,
 *     an LLM call. It consumes a worker and nothing else, which is precisely why it is so good at
 *     taking a site down: 40 workers all waiting 3 seconds on Stripe serve 13 requests per second
 *     no matter how much CPU is idle.
 *
 * CPU time is what is left over. That is an approximation — some of the remainder is disk, some is
 * the kernel — but it is the honest one available without a profiler in the request path, and it
 * errs toward blaming the web tier, which is the tier you can actually resize.
 */
final class ScenarioCost
{
    public const ACTOR_ANONYMOUS = 'anonymous';

    public const ACTOR_USER = 'user';

    public const ACTOR_EDITOR = 'editor';

    public const ACTOR_QUEUE = 'queue';

    public const SOURCE_MEASURED = 'measured';

    public const SOURCE_ESTIMATED = 'estimated';

    /**
     * @param  string  $key  Stable handle, e.g. `anon-uncached`.
     * @param  string  $label  Human name for the report.
     * @param  string  $actor  One of the ACTOR_* constants.
     * @param  float  $wallMs  Total server-side time for the request.
     * @param  float  $dbMs  Of that, time spent in the database.
     * @param  float  $externalMs  Of that, time spent blocked on an outbound HTTP call.
     * @param  float  $memoryMb  Peak memory the request needed.
     * @param  int  $queries  Number of database queries issued.
     * @param  bool  $bypassesPhp  True when the request is served by a reverse proxy, static cache or
     *                             CDN and never reaches PHP at all. Such requests still count as traffic but occupy no
     *                             worker, no connection and no CPU on the origin — the single biggest lever a Craft site
     *                             has, and the reason a cached and an uncached page must be separate costs rather than
     *                             one averaged one.
     * @param  string  $source  Whether these numbers were measured or assumed.
     * @param  int  $samples  How many requests the measurement averaged over.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $actor = self::ACTOR_ANONYMOUS,
        public readonly float $wallMs = 0.0,
        public readonly float $dbMs = 0.0,
        public readonly float $externalMs = 0.0,
        public readonly float $memoryMb = 0.0,
        public readonly int $queries = 0,
        public readonly bool $bypassesPhp = false,
        public readonly string $source = self::SOURCE_ESTIMATED,
        public readonly int $samples = 0,
    ) {}

    /**
     * Time on the web tier's CPU: whatever was not spent waiting on something else.
     *
     * Clamped at zero because measurement noise can put the parts above the whole — a request whose
     * database time is sampled a hair high should read as "no CPU worth speaking of", not as
     * negative CPU that quietly credits capacity back to the model.
     */
    public function cpuMs(): float
    {
        return max(0.0, $this->wallMs - $this->dbMs - $this->externalMs);
    }

    /** Wall time that actually occupies a PHP worker. Zero for proxy-cache hits. */
    public function phpWallMs(): float
    {
        return $this->bypassesPhp ? 0.0 : $this->wallMs;
    }

    public function phpDbMs(): float
    {
        return $this->bypassesPhp ? 0.0 : $this->dbMs;
    }

    public function phpCpuMs(): float
    {
        return $this->bypassesPhp ? 0.0 : $this->cpuMs();
    }

    public function phpMemoryMb(): float
    {
        return $this->bypassesPhp ? 0.0 : $this->memoryMb;
    }

    public function isMeasured(): bool
    {
        return $this->source === self::SOURCE_MEASURED;
    }

    public function withMeasurements(
        float $wallMs,
        float $dbMs,
        float $externalMs,
        float $memoryMb,
        int $queries,
        int $samples,
    ): self {
        return new self(
            key: $this->key,
            label: $this->label,
            actor: $this->actor,
            wallMs: $wallMs,
            dbMs: $dbMs,
            externalMs: $externalMs,
            memoryMb: $memoryMb,
            queries: $queries,
            bypassesPhp: $this->bypassesPhp,
            source: self::SOURCE_MEASURED,
            samples: $samples,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'actor' => $this->actor,
            'wallMs' => $this->wallMs,
            'dbMs' => $this->dbMs,
            'externalMs' => $this->externalMs,
            'memoryMb' => $this->memoryMb,
            'queries' => $this->queries,
            'bypassesPhp' => $this->bypassesPhp,
            'source' => $this->source,
            'samples' => $this->samples,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            key: (string) ($data['key'] ?? ''),
            label: (string) ($data['label'] ?? ''),
            actor: (string) ($data['actor'] ?? self::ACTOR_ANONYMOUS),
            wallMs: (float) ($data['wallMs'] ?? 0),
            dbMs: (float) ($data['dbMs'] ?? 0),
            externalMs: (float) ($data['externalMs'] ?? 0),
            memoryMb: (float) ($data['memoryMb'] ?? 0),
            queries: (int) ($data['queries'] ?? 0),
            bypassesPhp: (bool) ($data['bypassesPhp'] ?? false),
            source: (string) ($data['source'] ?? self::SOURCE_ESTIMATED),
            samples: (int) ($data['samples'] ?? 0),
        );
    }
}

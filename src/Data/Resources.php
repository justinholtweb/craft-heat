<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Data;

/**
 * What the machine actually has, as opposed to what the hosting plan claims.
 *
 * Every field here is something Heat would rather read than assume, and each one carries a note
 * saying which of those happened. That matters more than it sounds: the single most common way a
 * capacity prediction goes wrong is a confidently stated worker count that was really a guess, and
 * a projection built on a guessed pool size is a projection about a machine that does not exist.
 * Heat's rule is that an inferred number is always allowed, and never allowed to look measured.
 *
 * The numbers are deliberately about *concurrency limits*, not speed. How fast a core is shows up
 * in the measured cost of a request; how many of them there are is what decides where the wall is.
 */
final class Resources
{
    public const SOURCE_READ = 'read';

    public const SOURCE_INFERRED = 'inferred';

    public const SOURCE_DEFAULT = 'default';

    /**
     * @param  int  $phpWorkers  Requests PHP can execute at once — an FPM pool's pm.max_children, or
     *                           Apache's MaxRequestWorkers. The hard ceiling on concurrency for anything dynamic.
     * @param  float  $cpuCores  Cores available to the web tier. Fractional under a cgroup quota,
     *                           which is what most containerised hosting really gives you.
     * @param  float  $availableMemoryMb  RAM the worker pool may use, after the OS, the database and
     *                                    everything else on the box have taken theirs.
     * @param  float  $phpMemoryLimitMb  PHP's own per-request memory_limit.
     * @param  int  $dbMaxConnections  The database's connection limit.
     * @param  int  $dbReservedConnections  Connections held back for superusers and other clients.
     * @param  float  $dbCores  How many queries the database can genuinely run in parallel. Not the
     *                          connection limit — 151 connections on two cores runs two queries at a time and queues
     *                          the other 149, which is exactly the distinction that makes "we raised max_connections
     *                          and it got slower" a true story.
     * @param  bool  $databaseSharesHost  Whether the database competes for the same cores as PHP.
     * @param  int  $listenBacklog  How many requests may wait for a free worker before the socket
     *                              starts refusing them. Where a slow site turns into a 502.
     * @param  float  $requestTimeoutSeconds  When the web server gives up on a request — the other way
     *                                        a slow site turns into an error page.
     * @param  array<string, string>  $sources  Per-field provenance, keyed by field name.
     * @param  list<string>  $notes  Anything worth telling the reader about how this was determined.
     */
    public function __construct(
        public readonly int $phpWorkers = 0,
        public readonly float $cpuCores = 0.0,
        public readonly float $availableMemoryMb = 0.0,
        public readonly float $phpMemoryLimitMb = 0.0,
        public readonly int $dbMaxConnections = 0,
        public readonly int $dbReservedConnections = 0,
        public readonly float $dbCores = 0.0,
        public readonly bool $databaseSharesHost = true,
        public readonly int $listenBacklog = 511,
        public readonly float $requestTimeoutSeconds = 60.0,
        public readonly array $sources = [],
        public readonly array $notes = [],
    ) {}

    /**
     * How many workers the available RAM actually supports.
     *
     * Configuring pm.max_children beyond this is the classic way a site under load stops returning
     * 502s and starts returning nothing at all: the pool happily forks up to its configured size,
     * the box runs out of memory, and the OOM killer picks a victim that is very often the
     * database. A pool that is too big is a worse failure than a pool that is too small, because
     * the too-small one at least degrades in a way you can read in a log.
     */
    public function memoryLimitedWorkers(float $memoryPerWorkerMb): int
    {
        if ($memoryPerWorkerMb <= 0.0 || $this->availableMemoryMb <= 0.0) {
            return PHP_INT_MAX;
        }

        return max(1, (int) floor($this->availableMemoryMb / $memoryPerWorkerMb));
    }

    /**
     * The worker count Heat models with: the configured pool, or what RAM permits, whichever is
     * smaller.
     */
    public function effectiveWorkers(float $memoryPerWorkerMb): int
    {
        $configured = $this->phpWorkers > 0 ? $this->phpWorkers : PHP_INT_MAX;
        $byMemory = $this->memoryLimitedWorkers($memoryPerWorkerMb);
        $effective = min($configured, $byMemory);

        return $effective === PHP_INT_MAX ? 1 : max(1, $effective);
    }

    /** True when the configured pool is larger than RAM can support. */
    public function isOverProvisioned(float $memoryPerWorkerMb): bool
    {
        return $this->phpWorkers > 0
            && $this->memoryLimitedWorkers($memoryPerWorkerMb) < $this->phpWorkers;
    }

    /** Connections actually available to the application. */
    public function usableDbConnections(): int
    {
        return max(1, $this->dbMaxConnections - $this->dbReservedConnections);
    }

    public function sourceOf(string $field): string
    {
        return $this->sources[$field] ?? self::SOURCE_DEFAULT;
    }

    public function wasRead(string $field): bool
    {
        return $this->sourceOf($field) === self::SOURCE_READ;
    }

    /** @return list<string> Fields Heat had to guess at, which weaken every number downstream. */
    public function guessedFields(): array
    {
        $guessed = [];

        foreach (['phpWorkers', 'cpuCores', 'availableMemoryMb', 'dbMaxConnections', 'dbCores'] as $field) {
            if (! $this->wasRead($field)) {
                $guessed[] = $field;
            }
        }

        return $guessed;
    }

    /**
     * Applies explicit overrides — a console flag, or a CP field where the operator knows the real
     * production numbers and the machine Heat is running on is not it.
     *
     * Overriding marks the field as read rather than inferred, because a human who types
     * `--workers=64` because that is what production runs is a better source than any probe.
     *
     * @param  array<string, int|float|bool>  $overrides
     */
    public function withOverrides(array $overrides): self
    {
        $values = $this->toArray();
        $sources = $this->sources;
        $notes = $this->notes;

        foreach ($overrides as $field => $value) {
            if (! array_key_exists($field, $values) || $field === 'sources' || $field === 'notes') {
                continue;
            }

            $values[$field] = $value;
            $sources[$field] = self::SOURCE_READ;
            $notes[] = sprintf('%s overridden to %s.', $field, var_export($value, true));
        }

        $values['sources'] = $sources;
        $values['notes'] = $notes;

        return self::fromArray($values);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'phpWorkers' => $this->phpWorkers,
            'cpuCores' => $this->cpuCores,
            'availableMemoryMb' => $this->availableMemoryMb,
            'phpMemoryLimitMb' => $this->phpMemoryLimitMb,
            'dbMaxConnections' => $this->dbMaxConnections,
            'dbReservedConnections' => $this->dbReservedConnections,
            'dbCores' => $this->dbCores,
            'databaseSharesHost' => $this->databaseSharesHost,
            'listenBacklog' => $this->listenBacklog,
            'requestTimeoutSeconds' => $this->requestTimeoutSeconds,
            'sources' => $this->sources,
            'notes' => $this->notes,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            phpWorkers: (int) ($data['phpWorkers'] ?? 0),
            cpuCores: (float) ($data['cpuCores'] ?? 0),
            availableMemoryMb: (float) ($data['availableMemoryMb'] ?? 0),
            phpMemoryLimitMb: (float) ($data['phpMemoryLimitMb'] ?? 0),
            dbMaxConnections: (int) ($data['dbMaxConnections'] ?? 0),
            dbReservedConnections: (int) ($data['dbReservedConnections'] ?? 0),
            dbCores: (float) ($data['dbCores'] ?? 0),
            databaseSharesHost: (bool) ($data['databaseSharesHost'] ?? true),
            listenBacklog: (int) ($data['listenBacklog'] ?? 511),
            requestTimeoutSeconds: (float) ($data['requestTimeoutSeconds'] ?? 60),
            sources: (array) ($data['sources'] ?? []),
            notes: array_values((array) ($data['notes'] ?? [])),
        );
    }
}

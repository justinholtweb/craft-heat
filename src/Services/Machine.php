<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Services;

use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Probes\CraftProbe;
use JustinHoltWeb\Heat\Probes\DatabaseProbe;
use JustinHoltWeb\Heat\Probes\PhpProbe;
use JustinHoltWeb\Heat\Probes\ServerProbe;

/**
 * Assembles the four probes into the one thing the model needs: what this machine can do at once.
 *
 * The work here is mostly bookkeeping about certainty. Each field arrives either read from the
 * machine, inferred from something else, or defaulted, and which of those it was travels with the
 * value all the way into the report. It would be easy — and much shorter — to fill the gaps with
 * plausible numbers and present a tidy result. It would also make the tool worthless, because the
 * gaps are exactly where a capacity prediction goes wrong, and a reader who cannot see them has no
 * way to know which parts of the answer to argue with.
 */
class Machine
{
    private ?Resources $resources = null;

    private ServerProbe $serverProbe;

    private PhpProbe $phpProbe;

    private DatabaseProbe $databaseProbe;

    private CraftProbe $craftProbe;

    public function __construct(
        private readonly Settings $settings,
    ) {
        $this->serverProbe = new ServerProbe;
        $this->phpProbe = new PhpProbe;
        $this->databaseProbe = new DatabaseProbe;
        $this->craftProbe = new CraftProbe;
    }

    /**
     * What the model runs against: probed values, with any explicit overrides applied on top.
     */
    public function resources(): Resources
    {
        if ($this->resources !== null) {
            return $this->resources;
        }

        return $this->resources = $this->probeResources()->withOverrides($this->settings->machineOverrides());
    }

    /** Discards the memoised resources, so the next call re-probes. */
    public function forget(): void
    {
        $this->resources = null;
    }

    /**
     * Everything the probes found, for the machine report.
     *
     * @return array{server: array<string, mixed>, php: array<string, mixed>, database: array<string, mixed>, craft: array<string, mixed>}
     */
    public function report(): array
    {
        $server = $this->serverProbe->probe();

        return [
            'server' => $server,
            'php' => $this->phpProbe->probe($this->usableMemory($server)),
            'database' => $this->databaseProbe->probe($server['cpuCores']),
            'craft' => $this->craftProbe->probe(),
        ];
    }

    /**
     * @return list<array{level: string, message: string, key: string}>
     */
    public function findings(): array
    {
        return $this->craftProbe->findings();
    }

    /**
     * The fields the settings override, which a report shows as stated rather than probed.
     *
     * @return list<string>
     */
    public function overriddenFields(): array
    {
        return array_keys($this->settings->machineOverrides());
    }

    private function probeResources(): Resources
    {
        $server = $this->serverProbe->probe();
        $memory = $this->usableMemory($server);
        $php = $this->phpProbe->probe($memory);
        $database = $this->databaseProbe->probe($server['cpuCores']);

        $sources = [];
        $notes = [];

        // --- Cores -----------------------------------------------------------------------------
        $cores = $server['cpuCores'];

        if ($cores !== null) {
            $sources['cpuCores'] = Resources::SOURCE_READ;
            $notes[] = sprintf('%s cores, from %s.', rtrim(rtrim(number_format($cores, 2), '0'), '.'), $server['cpuSource']);
        } else {
            $cores = 2.0;
            $sources['cpuCores'] = Resources::SOURCE_DEFAULT;
            $notes[] = 'Core count could not be read; assuming 2.';
        }

        // --- Memory ----------------------------------------------------------------------------
        if ($memory !== null) {
            $sources['availableMemoryMb'] = $server['availableMemoryMb'] !== null
                ? Resources::SOURCE_READ
                : Resources::SOURCE_INFERRED;
            $notes[] = $server['availableMemoryMb'] !== null
                ? sprintf('%s MB free for the worker pool, from %s.', number_format($memory), $server['memorySource'])
                : sprintf('No free-memory figure available; taking 70%% of the %s MB total as the pool\'s share.', number_format($server['totalMemoryMb'] ?? 0));
        } else {
            $memory = 0.0;
            $sources['availableMemoryMb'] = Resources::SOURCE_DEFAULT;
            $notes[] = 'Memory could not be read, so the pool is not checked against RAM at all.';
        }

        // --- Workers ---------------------------------------------------------------------------
        $workers = $php['workers'];

        if ($workers !== null && $php['poolFile'] !== null) {
            $sources['phpWorkers'] = Resources::SOURCE_READ;
            $notes[] = sprintf('%d workers, read from %s.', $workers, $php['poolFile']);
        } elseif ($workers !== null) {
            $sources['phpWorkers'] = Resources::SOURCE_INFERRED;
            $notes[] = sprintf('%d workers, %s — no pool configuration was readable.', $workers, $php['workerSource']);
        } else {
            $workers = 10;
            $sources['phpWorkers'] = Resources::SOURCE_DEFAULT;
            $notes[] = 'Worker count is unknown; assuming 10. This is the number that most changes the answer — set it explicitly.';
        }

        // --- Database --------------------------------------------------------------------------
        $maxConnections = $database['maxConnections'];

        if ($maxConnections !== null && $maxConnections > 0) {
            $sources['dbMaxConnections'] = Resources::SOURCE_READ;
            $notes[] = sprintf('%d database connections (%s).', $maxConnections, $database['driver']);
        } else {
            $maxConnections = 151;
            $sources['dbMaxConnections'] = Resources::SOURCE_DEFAULT;
            $notes[] = 'Connection limit could not be read; assuming MySQL\'s default of 151.';
        }

        $dbCores = $database['cores'];

        if ($dbCores !== null && $dbCores > 0) {
            // Inferred, never read: no database server exposes how many queries it can genuinely
            // run at once, so this is the host's core count wearing a different hat.
            $sources['dbCores'] = Resources::SOURCE_INFERRED;
            $notes[] = sprintf('Query parallelism taken as %s (%s).', rtrim(rtrim(number_format($dbCores, 2), '0'), '.'), $database['coreSource']);
        } else {
            $dbCores = $cores;
            $sources['dbCores'] = Resources::SOURCE_DEFAULT;
            $notes[] = 'Query parallelism unknown; assuming it matches the web tier.';
        }

        // --- Timeouts and backlog --------------------------------------------------------------
        $maxExecution = (float) $php['maxExecutionTime'];
        // A max_execution_time of 0 means PHP will never stop; the web server in front of it
        // certainly will, and 60 seconds is the near-universal default for that.
        $timeout = $maxExecution > 0 ? min($maxExecution, 60.0) : 60.0;

        return new Resources(
            phpWorkers: (int) $workers,
            cpuCores: (float) $cores,
            availableMemoryMb: (float) $memory,
            phpMemoryLimitMb: (float) ($php['memoryLimitMb'] ?? 0),
            dbMaxConnections: (int) $maxConnections,
            dbReservedConnections: (int) ($database['reservedConnections'] ?? 0),
            dbCores: (float) $dbCores,
            databaseSharesHost: (bool) $database['sharesHost'],
            listenBacklog: (int) ($php['listenBacklog'] ?? 511),
            requestTimeoutSeconds: $timeout,
            sources: $sources,
            notes: $notes,
        );
    }

    /**
     * Memory the worker pool may realistically use.
     *
     * Free memory when the machine reports it, otherwise 70% of the total — the rest belongs to the
     * OS, the database and everything else sharing the box. Sizing a pool against the full figure
     * is how a machine ends up choosing between the worker that is serving a page and the database
     * that page is waiting on.
     *
     * @param  array<string, mixed>  $server
     */
    private function usableMemory(array $server): ?float
    {
        if ($server['availableMemoryMb'] !== null) {
            return (float) $server['availableMemoryMb'];
        }

        if ($server['totalMemoryMb'] !== null) {
            return (float) $server['totalMemoryMb'] * 0.7;
        }

        return null;
    }
}

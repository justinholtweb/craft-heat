<?php

namespace justinholtweb\heat\probes;

use Craft;
use Throwable;

/**
 * What the database will let the site do at once.
 *
 * Two numbers, and the whole point is that they are different numbers. `max_connections` is how
 * many clients may be *connected*; it is usually in the hundreds, it is what everybody quotes, and
 * it is not a throughput limit. How many queries the server can genuinely run *at the same time* is
 * a function of its cores, and it is usually a small number. Confusing the two is why "we raised
 * max_connections and it got slower" is a thing people say — four hundred connections on four cores
 * does not run four hundred queries, it runs four and queues three hundred and ninety-six, and the
 * queueing costs more than the refusal would have.
 *
 * Heat reports both, models both, and tells them apart.
 */
final class DatabaseProbe
{
    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /**
     * @param float|null $hostCores Cores of the machine PHP is on, used when the database shares it.
     * @return array<string, mixed>
     */
    public function probe(?float $hostCores = null): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $db = Craft::$app->getDb();
        $driver = $db->getDriverName();
        $sharesHost = $this->sharesHost();

        $base = [
            'driver' => $driver,
            'version' => null,
            'sharesHost' => $sharesHost,
            'maxConnections' => null,
            'reservedConnections' => 0,
            'connected' => null,
            'maxUsed' => null,
            'bufferPoolMb' => null,
            'cores' => null,
            'coreSource' => 'unknown',
            'error' => null,
        ];

        try {
            $base = $driver === 'pgsql'
                ? array_merge($base, $this->postgres())
                : array_merge($base, $this->mysql());
        } catch (Throwable $e) {
            // A probe that cannot read the database is a gap in a report, not a failed request.
            $base['error'] = $e->getMessage();
        }

        // Real query parallelism is not exposed by any server variable, so it is inferred from the
        // cores available — which is only knowable when the database is on this machine. Off-host,
        // Heat says so rather than inventing a figure, and asks to be told.
        if ($sharesHost && $hostCores !== null) {
            $base['cores'] = $hostCores;
            $base['coreSource'] = 'same host as PHP';
        } elseif ($hostCores !== null) {
            $base['cores'] = $hostCores;
            $base['coreSource'] = 'assumed same size as the web tier';
        }

        return $this->data = $base;
    }

    /**
     * @return array<string, mixed>
     */
    private function mysql(): array
    {
        return [
            'version' => $this->variable('version'),
            'maxConnections' => (int)$this->variable('max_connections'),
            'bufferPoolMb' => ($size = $this->variable('innodb_buffer_pool_size')) !== null
                ? (float)$size / 1048576
                : null,
            'connected' => (int)$this->status('Threads_connected'),
            'maxUsed' => (int)$this->status('Max_used_connections'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function postgres(): array
    {
        $db = Craft::$app->getDb();

        $max = (int)$db->createCommand('SHOW max_connections')->queryScalar();
        $reserved = (int)$db->createCommand('SHOW superuser_reserved_connections')->queryScalar();
        $shared = (string)$db->createCommand('SHOW shared_buffers')->queryScalar();
        $connected = (int)$db->createCommand('SELECT count(*) FROM pg_stat_activity')->queryScalar();

        return [
            'version' => (string)$db->createCommand('SHOW server_version')->queryScalar(),
            'maxConnections' => $max,
            'reservedConnections' => $reserved,
            'bufferPoolMb' => $this->postgresSizeToMb($shared),
            'connected' => $connected,
        ];
    }

    private function variable(string $name): ?string
    {
        $row = Craft::$app->getDb()
            ->createCommand('SHOW VARIABLES LIKE :name', [':name' => $name])
            ->queryOne();

        return is_array($row) ? (string)($row['Value'] ?? '') : null;
    }

    private function status(string $name): ?string
    {
        $row = Craft::$app->getDb()
            ->createCommand('SHOW STATUS LIKE :name', [':name' => $name])
            ->queryOne();

        return is_array($row) ? (string)($row['Value'] ?? '') : null;
    }

    private function postgresSizeToMb(string $value): ?float
    {
        if (preg_match('/^(\d+)\s*([kMGT]B)?$/i', trim($value), $m) !== 1) {
            return null;
        }

        return (float)$m[1] * match (strtoupper($m[2] ?? '')) {
            'KB' => 1 / 1024,
            'GB' => 1024,
            'TB' => 1048576,
            default => 1,
        };
    }

    /**
     * Whether the database is on the same machine as PHP.
     *
     * Decides whether its CPU competes with template rendering for the same cores, which changes
     * where the bottleneck lands — so it is worth getting right rather than assuming.
     */
    private function sharesHost(): bool
    {
        $dsn = Craft::$app->getDb()->dsn;

        if (str_contains($dsn, 'unix_socket=')) {
            return true;
        }

        $host = null;

        if (preg_match('/host=([^;]+)/i', $dsn, $m) === 1) {
            $host = strtolower(trim($m[1]));
        }

        if ($host === null || $host === '') {
            // No host in the DSN means a local socket by default in both MySQL and Postgres.
            return true;
        }

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }
}

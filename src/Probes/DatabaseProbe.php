<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Probes;

use Illuminate\Support\Facades\DB;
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
 * Heat reports both, models both, and tells them apart. Read through Laravel's default connection,
 * which is the one Craft 6 runs on.
 */
final class DatabaseProbe
{
    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /**
     * @param  float|null  $hostCores  Cores of the machine PHP is on, used when the database shares it.
     * @return array<string, mixed>
     */
    public function probe(?float $hostCores = null): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $driver = 'unknown';

        try {
            $driver = DB::connection()->getDriverName();
        } catch (Throwable) {
        }

        $sharesHost = $this->sharesHost($driver);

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
            $base = match ($driver) {
                'pgsql' => array_merge($base, $this->postgres()),
                'mysql', 'mariadb' => array_merge($base, $this->mysql()),
                default => $base,
            };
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
            'maxConnections' => (int) $this->variable('max_connections'),
            'bufferPoolMb' => ($size = $this->variable('innodb_buffer_pool_size')) !== null
                ? (float) $size / 1048576
                : null,
            'connected' => (int) $this->status('Threads_connected'),
            'maxUsed' => (int) $this->status('Max_used_connections'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function postgres(): array
    {
        return [
            'version' => (string) $this->scalar('SHOW server_version'),
            'maxConnections' => (int) $this->scalar('SHOW max_connections'),
            'reservedConnections' => (int) $this->scalar('SHOW superuser_reserved_connections'),
            'bufferPoolMb' => $this->postgresSizeToMb((string) $this->scalar('SHOW shared_buffers')),
            'connected' => (int) $this->scalar('SELECT count(*) FROM pg_stat_activity'),
        ];
    }

    private function variable(string $name): ?string
    {
        $row = DB::selectOne('SHOW VARIABLES LIKE ?', [$name]);

        return $row !== null ? (string) (((array) $row)['Value'] ?? '') : null;
    }

    private function status(string $name): ?string
    {
        $row = DB::selectOne('SHOW STATUS LIKE ?', [$name]);

        return $row !== null ? (string) (((array) $row)['Value'] ?? '') : null;
    }

    private function scalar(string $sql): mixed
    {
        $row = DB::selectOne($sql);

        if ($row === null) {
            return null;
        }

        $values = array_values((array) $row);

        return $values[0] ?? null;
    }

    private function postgresSizeToMb(string $value): ?float
    {
        if (preg_match('/^(\d+)\s*([kMGT]B)?$/i', trim($value), $m) !== 1) {
            return null;
        }

        return (float) $m[1] * match (strtoupper($m[2] ?? '')) {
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
     * where the bottleneck lands — so it is worth getting right rather than assuming. Read from the
     * connection's configuration (`config/database.php`) rather than a DSN string.
     */
    private function sharesHost(string $driver): bool
    {
        if ($driver === 'sqlite') {
            return true;
        }

        try {
            $config = DB::connection()->getConfig();
        } catch (Throwable) {
            return true;
        }

        if (! empty($config['unix_socket'])) {
            return true;
        }

        $host = $config['host'] ?? null;

        if (is_array($host)) {
            $host = $host[0] ?? null;
        }

        $host = is_string($host) ? strtolower(trim($host)) : '';

        if ($host === '') {
            // No host means a local socket by default in both MySQL and Postgres.
            return true;
        }

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }
}

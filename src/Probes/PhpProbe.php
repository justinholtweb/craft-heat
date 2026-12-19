<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Probes;

use JustinHoltWeb\Heat\Support\System;

/**
 * How many requests PHP will run at once, and how it is configured to run them.
 *
 * The worker count is the most important number Heat has and the hardest one to obtain. PHP running
 * inside FPM has no API for asking the pool how large it is — the FPM status page would say, but it
 * is off on most installs and unreachable on the rest — so this reads the pool configuration files
 * directly, across the four or five layouts the various distributions and Homebrew have settled on.
 *
 * When that fails there is a fallback, and the fallback is honest about being one: divide the RAM
 * by PHP's own memory_limit, which is roughly the calculation a sysadmin does by hand and roughly
 * as reliable. Every consumer of this data can tell the two apart, because a projection built on a
 * guessed pool size is a different kind of claim from one built on a read one.
 */
final class PhpProbe
{
    /** Pool configuration lives in a different place on nearly every distribution. */
    private const POOL_GLOBS = [
        '/usr/local/etc/php-fpm.d/*.conf',
        '/usr/local/etc/php/php-fpm.d/*.conf',
        '/etc/php/*/fpm/pool.d/*.conf',
        '/etc/php-fpm.d/*.conf',
        '/etc/php*/php-fpm.d/*.conf',
        '/etc/php*/php-fpm.conf',
        '/opt/homebrew/etc/php/*/php-fpm.d/*.conf',
        '/opt/bitnami/php/etc/php-fpm.d/*.conf',
    ];

    private const APACHE_GLOBS = [
        '/etc/apache2/mods-enabled/mpm_*.conf',
        '/etc/apache2/mods-available/mpm_*.conf',
        '/etc/httpd/conf.modules.d/*mpm*.conf',
    ];

    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /**
     * @param  float|null  $availableMemoryMb  Used only for the fallback estimate.
     * @return array<string, mixed>
     */
    public function probe(?float $availableMemoryMb = null): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $memoryLimit = System::iniSizeToMb(ini_get('memory_limit'));
        [$workers, $workerSource, $poolFile, $poolMode] = $this->workers($availableMemoryMb, $memoryLimit);

        return $this->data = [
            'version' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'memoryLimitMb' => $memoryLimit,
            'maxExecutionTime' => (float) ini_get('max_execution_time'),
            'workers' => $workers,
            'workerSource' => $workerSource,
            'poolFile' => $poolFile,
            'poolMode' => $poolMode,
            'listenBacklog' => $this->listenBacklog(),
            'opcacheEnabled' => $this->opcacheEnabled(),
            'opcacheMemoryMb' => System::iniSizeToMb(ini_get('opcache.memory_consumption')),
            'opcacheValidateTimestamps' => (bool) ini_get('opcache.validate_timestamps'),
            'opcacheMaxFiles' => (int) ini_get('opcache.max_accelerated_files'),
        ];
    }

    /**
     * @return array{0: int|null, 1: string, 2: string|null, 3: string|null}
     */
    private function workers(?float $availableMemoryMb, ?float $memoryLimitMb): array
    {
        foreach ($this->poolFiles() as $file) {
            $contents = System::read($file);

            if ($contents === null) {
                continue;
            }

            $max = System::match('/^\s*pm\.max_children\s*=\s*(\d+)/mi', $contents);

            if ($max !== null && (int) $max > 0) {
                $mode = System::match('/^\s*pm\s*=\s*(\w+)/mi', $contents);

                return [(int) $max, 'pm.max_children', $file, $mode];
            }
        }

        foreach (self::APACHE_GLOBS as $glob) {
            foreach (System::glob($glob) as $file) {
                $max = System::match('/^\s*MaxRequestWorkers\s+(\d+)/mi', System::read($file));

                if ($max !== null && (int) $max > 0) {
                    return [(int) $max, 'MaxRequestWorkers', $file, 'prefork'];
                }
            }
        }

        // The hand calculation, made explicit. Seventy percent of RAM rather than all of it,
        // because the database, the OS and everything else on the box need somewhere to live, and
        // a pool sized to the last megabyte is a pool that gets its workers killed.
        if ($availableMemoryMb !== null && $memoryLimitMb !== null && $memoryLimitMb > 0) {
            $estimate = max(1, (int) floor(($availableMemoryMb * 0.7) / $memoryLimitMb));

            return [$estimate, 'estimated from RAM ÷ memory_limit', null, null];
        }

        return [null, 'unknown', null, null];
    }

    /**
     * Every readable pool file, with the ones belonging to the PHP that is actually running first.
     *
     * A machine with more than one PHP installed — which is every Debian box that has ever been
     * upgraded, and every DDEV container, which ships configuration for the whole range — has a
     * pool file per version sitting side by side. Taking the first the glob happens to return means
     * reading `/etc/php/5.6/fpm/pool.d/www.conf` on a site running 8.3, and reporting a worker
     * count belonging to an interpreter that has not run in years. Wrong in a way that looks
     * entirely plausible, which is the worst kind.
     *
     * So candidates whose path contains the running version win, and the rest are kept as a
     * fallback for the layouts that do not put a version in the path at all.
     *
     * @return list<string>
     */
    private function poolFiles(): array
    {
        $version = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

        $matching = [];
        $others = [];

        foreach (self::POOL_GLOBS as $glob) {
            $files = System::glob($glob);
            sort($files);

            foreach ($files as $file) {
                if (str_contains($file, '/'.$version.'/') || str_contains($file, '/php'.$version.'/')) {
                    $matching[] = $file;
                } elseif (preg_match('#/(?:php)?\d+\.\d+/#', $file) === 1) {
                    // A different version's configuration, explicitly. Never used — a wrong answer
                    // read confidently off disk is worse than an honest estimate.
                    continue;
                } else {
                    $others[] = $file;
                }
            }
        }

        return array_merge($matching, $others);
    }

    private function listenBacklog(): ?int
    {
        foreach ($this->poolFiles() as $file) {
            $backlog = System::match('/^\s*listen\.backlog\s*=\s*(-?\d+)/mi', System::read($file));

            if ($backlog !== null) {
                // -1 means "as large as the kernel allows", which is a real number the kernel knows
                // and this cannot read. Left to the caller's default rather than invented here.
                return (int) $backlog >= 0 ? (int) $backlog : null;
            }
        }

        return null;
    }

    private function opcacheEnabled(): bool
    {
        if (! function_exists('opcache_get_status')) {
            return false;
        }

        try {
            $status = @opcache_get_status(false);
        } catch (\Throwable) {
            return false;
        }

        return is_array($status) && ($status['opcache_enabled'] ?? false) === true;
    }
}

<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Probes;

use JustinHoltWeb\Heat\Support\System;

/**
 * How many cores and how much memory this machine will actually let PHP have.
 *
 * The distinction that makes this worth writing rather than calling `nproc`: on anything
 * containerised — which now means most hosting, and certainly means every local DDEV site — the
 * host's core count is a lie. `/proc/cpuinfo` faithfully reports the 32 cores of the machine the
 * container is scheduled on, while the cgroup quota says the container may use two of them. Size a
 * worker pool off the first number and the container gets throttled into the ground with every
 * dashboard showing idle CPU, which is one of the more baffling ways for a site to be slow.
 *
 * So the cgroup is consulted first, in both v2 and v1 layouts, and the host's figures are the
 * fallback rather than the answer.
 */
final class ServerProbe
{
    /** @var array<string, mixed>|null */
    private ?array $data = null;

    /**
     * @return array{
     *     cpuCores: float|null, cpuSource: string,
     *     totalMemoryMb: float|null, availableMemoryMb: float|null, memorySource: string,
     *     containerised: bool, os: string, loadAverage: list<float>|null
     * }
     */
    public function probe(): array
    {
        if ($this->data !== null) {
            return $this->data;
        }

        [$cores, $cpuSource] = $this->cpuCores();
        [$total, $available, $memorySource] = $this->memory();

        $load = function_exists('sys_getloadavg') ? @sys_getloadavg() : false;

        return $this->data = [
            'cpuCores' => $cores,
            'cpuSource' => $cpuSource,
            'totalMemoryMb' => $total,
            'availableMemoryMb' => $available,
            'memorySource' => $memorySource,
            'containerised' => System::isContainerised(),
            'os' => PHP_OS_FAMILY,
            'loadAverage' => $load === false ? null : array_map('floatval', $load),
        ];
    }

    /**
     * @return array{0: float|null, 1: string}
     */
    private function cpuCores(): array
    {
        // cgroup v2: "<quota> <period>", or "max <period>" when uncapped.
        $cpuMax = System::readValue('/sys/fs/cgroup/cpu.max');

        if ($cpuMax !== null && preg_match('/^(\d+)\s+(\d+)$/', $cpuMax, $m) === 1 && (int) $m[2] > 0) {
            return [(int) $m[1] / (int) $m[2], 'cgroup v2 quota'];
        }

        // cgroup v1: quota and period in separate files, quota of -1 meaning uncapped.
        $quota = System::readValue('/sys/fs/cgroup/cpu/cpu.cfs_quota_us');
        $period = System::readValue('/sys/fs/cgroup/cpu/cpu.cfs_period_us');

        if ($quota !== null && $period !== null && (int) $quota > 0 && (int) $period > 0) {
            return [(int) $quota / (int) $period, 'cgroup v1 quota'];
        }

        $cpuinfo = System::read('/proc/cpuinfo');

        if ($cpuinfo !== null) {
            $count = preg_match_all('/^processor\s*:/mi', $cpuinfo);

            if ($count > 0) {
                return [(float) $count, '/proc/cpuinfo'];
            }
        }

        $sysctl = System::exec('sysctl -n hw.ncpu');

        if ($sysctl !== null && (int) $sysctl > 0) {
            return [(float) (int) $sysctl, 'sysctl hw.ncpu'];
        }

        $nproc = System::exec('nproc');

        if ($nproc !== null && (int) $nproc > 0) {
            return [(float) (int) $nproc, 'nproc'];
        }

        return [null, 'unknown'];
    }

    /**
     * @return array{0: float|null, 1: float|null, 2: string}
     */
    private function memory(): array
    {
        // A cgroup memory limit is the ceiling that actually kills processes, so it wins over the
        // host's total even when the host has far more.
        foreach (['/sys/fs/cgroup/memory.max', '/sys/fs/cgroup/memory/memory.limit_in_bytes'] as $path) {
            $limit = System::readValue($path);

            if ($limit === null || $limit === 'max') {
                continue;
            }

            $bytes = (float) $limit;

            // cgroup v1 signals "no limit" with a number close to PHP_INT_MAX rather than a word.
            if ($bytes > 0 && $bytes < 1.0e15) {
                $mb = System::bytesToMb($bytes);
                $current = System::readValue(str_replace(['memory.max', 'memory.limit_in_bytes'], ['memory.current', 'memory.usage_in_bytes'], $path));
                $available = $current !== null ? max(0.0, $mb - System::bytesToMb((float) $current)) : null;

                return [$mb, $available, 'cgroup limit'];
            }
        }

        $meminfo = System::read('/proc/meminfo');

        if ($meminfo !== null) {
            $total = System::match('/^MemTotal:\s+(\d+)\s+kB/mi', $meminfo);
            $available = System::match('/^MemAvailable:\s+(\d+)\s+kB/mi', $meminfo);

            if ($total !== null) {
                return [
                    (float) $total / 1024,
                    $available !== null ? (float) $available / 1024 : null,
                    '/proc/meminfo',
                ];
            }
        }

        $memsize = System::exec('sysctl -n hw.memsize');

        if ($memsize !== null && (float) $memsize > 0) {
            return [System::bytesToMb((float) $memsize), null, 'sysctl hw.memsize'];
        }

        return [null, null, 'unknown'];
    }
}

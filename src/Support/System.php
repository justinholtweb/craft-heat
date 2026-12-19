<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Support;

/**
 * Reading things off the machine without ever being the reason a page 500s.
 *
 * Every method here is written for the host that says no. Shared hosting disables `shell_exec`,
 * containers have no `/proc/meminfo`, macOS has no `/proc` at all, open_basedir hides half the
 * filesystem, and a `glob()` on an unreadable directory returns `false` rather than an empty array.
 * A probe that assumes otherwise does not degrade — it throws, in a control-panel screen whose
 * entire job is to tell you about your server.
 *
 * So: no exceptions leave this class, absence is always `null` rather than a guess, and the caller
 * decides what to do about not knowing.
 */
final class System
{
    /** Reads a file, or returns null if it does not exist, is unreadable, or is hidden by policy. */
    public static function read(string $path): ?string
    {
        if (! @is_file($path) || ! @is_readable($path)) {
            return null;
        }

        $contents = @file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    /** Reads a file expected to hold a single value, trimmed. */
    public static function readValue(string $path): ?string
    {
        $contents = self::read($path);

        return $contents === null ? null : trim($contents);
    }

    /**
     * Runs a command, or returns null if the host has disabled the ability to.
     *
     * Only ever used for reading — `nproc`, `sysctl -n`. Anything that needs to *change* something
     * has no business being in a probe.
     */
    public static function exec(string $command): ?string
    {
        if (! self::canExec()) {
            return null;
        }

        try {
            $output = @shell_exec($command.' 2>/dev/null');
        } catch (\Throwable) {
            return null;
        }

        if ($output === null || $output === false) {
            return null;
        }

        $output = trim($output);

        return $output === '' ? null : $output;
    }

    /** Whether shell_exec is both present and not on the disable_functions list. */
    public static function canExec(): bool
    {
        if (! function_exists('shell_exec')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('shell_exec', $disabled, true);
    }

    /**
     * Expands a glob pattern, tolerating the several ways it can fail quietly.
     *
     * @return list<string>
     */
    public static function glob(string $pattern): array
    {
        $matches = @glob($pattern, GLOB_NOSORT);

        return $matches === false ? [] : $matches;
    }

    /**
     * Parses a PHP ini shorthand size ("512M", "2G", "134217728") into megabytes.
     *
     * Returns null for the unlimited marker rather than a large number, because "no limit" and "a
     * very high limit" lead to different advice and collapsing them loses that.
     */
    public static function iniSizeToMb(string|false|null $value): ?float
    {
        if ($value === false || $value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || $value === '-1') {
            return null;
        }

        $unit = strtolower(substr($value, -1));
        $number = (float) $value;

        return match ($unit) {
            'g' => $number * 1024,
            'm' => $number,
            'k' => $number / 1024,
            default => $number / 1048576,
        };
    }

    public static function bytesToMb(float $bytes): float
    {
        return $bytes / 1048576;
    }

    /**
     * Whether this looks like a container.
     *
     * Matters because a container's limits are the ones that bind, and they live somewhere
     * completely different from the host's: a box reporting 32 cores through `/proc/cpuinfo` may
     * have a CPU quota of two, and sizing a worker pool off the former is how a container ends up
     * being throttled into the ground while every dashboard shows plenty of idle CPU.
     */
    public static function isContainerised(): bool
    {
        if (@is_file('/.dockerenv')) {
            return true;
        }

        $cgroup = self::read('/proc/1/cgroup');

        if ($cgroup !== null && preg_match('/docker|kubepods|containerd|lxc/i', $cgroup) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Pulls the first capture group of a pattern out of some text.
     */
    public static function match(string $pattern, ?string $subject): ?string
    {
        if ($subject === null) {
            return null;
        }

        return preg_match($pattern, $subject, $matches) === 1 ? $matches[1] : null;
    }
}

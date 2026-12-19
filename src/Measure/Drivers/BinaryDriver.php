<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure\Drivers;

use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Process;
use JustinHoltWeb\Heat\Measure\Plan;
use RuntimeException;
use Throwable;

/**
 * Runs a {@see Plan} with `heat-load`, the separate load generator.
 *
 * Spawned through Laravel's `Process` with an argument list, so no shell ever sees the path or the
 * arguments, and with the plan on stdin — never on the command line, where every user on the box can
 * read it in the process table, and never in a temporary file, where it would outlive the run. The
 * plan holds two probe tokens and a password.
 *
 * The binary's stdout is JSON Lines and nothing else, read as it streams so a pass cut short keeps
 * what it measured; its stderr is diagnostics, kept (the last few lines) for the error message. The
 * hard timeout is the plan's own time budget plus thirty seconds: the binary enforces the budget
 * itself, and this only exists for the binary that does not.
 *
 * `heat-load` exits 0 when it ran (even if a limit stopped it), 1 when its output could not be
 * written, 2 on a usage error, 3 for a plan it refuses, 4 when the site cannot be reached at all,
 * and 130 when interrupted.
 */
final class BinaryDriver implements Driver
{
    public const int GRACE_SECONDS = 30;

    private const int STDERR_LIMIT = 4096;

    private ?string $version = null;

    private string $stderr = '';

    private int $invalidLines = 0;

    public function __construct(
        public readonly string $binary,
        private readonly int $graceSeconds = self::GRACE_SECONDS,
    ) {}

    public function name(): string
    {
        return $this->version !== null ? 'heat-load '.$this->version : 'heat-load';
    }

    /** Lines on stdout that were not events. Reported, never fatal. */
    public function invalidLines(): int
    {
        return $this->invalidLines;
    }

    /** Whether this PHP may start another process at all. Laravel's `Process` needs `proc_open()`. */
    public static function procOpenAvailable(): bool
    {
        if (! function_exists('proc_open') || ! function_exists('proc_get_status')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('proc_open', $disabled, true);
    }

    /**
     * Where `heat-load` is: the configured path if there is one (and only that), otherwise
     * `$HEAT_LOAD_BINARY`, then `vendor/bin/heat-load`, then each directory on the PATH. Only an
     * existing, executable regular file is accepted.
     *
     * @return array{path: string|null, looked: list<string>}
     */
    public static function locate(?string $configured, ?string $envBinary, ?string $vendorBin, ?string $pathEnv): array
    {
        $candidates = [];

        if ($configured !== null && $configured !== '') {
            $candidates[] = $configured;
        } else {
            if ($envBinary !== null && $envBinary !== '') {
                $candidates[] = $envBinary;
            }

            if ($vendorBin !== null && $vendorBin !== '') {
                $candidates[] = rtrim($vendorBin, '/\\').DIRECTORY_SEPARATOR.self::fileName();
            }

            foreach (explode(PATH_SEPARATOR, (string) $pathEnv) as $directory) {
                if (trim($directory) !== '') {
                    $candidates[] = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.self::fileName();
                }
            }
        }

        foreach ($candidates as $candidate) {
            if (self::isRunnable($candidate)) {
                return ['path' => $candidate, 'looked' => $candidates];
            }
        }

        return ['path' => null, 'looked' => $candidates];
    }

    public static function isRunnable(string $path): bool
    {
        clearstatcache(true, $path);

        return is_file($path) && is_executable($path);
    }

    /**
     * @throws HeatLoadUnavailable when the binary cannot be started or exits before its `start` line.
     * @throws RuntimeException when it overruns or fails after it started; what it reported is kept.
     */
    public function run(Plan $plan, callable $emit): void
    {
        if (! self::procOpenAvailable()) {
            throw new HeatLoadUnavailable('proc_open() is disabled on this PHP, so heat-load cannot be started.');
        }

        $limit = $plan->limits['maxRunSeconds'] + $this->graceSeconds;

        $this->version = null;
        $this->stderr = '';
        $this->invalidLines = 0;

        $started = false;
        $buffer = '';

        $watch = function (string $type, string $output) use (&$buffer, &$started, $emit): void {
            if ($type !== 'out') {
                $this->stderr = substr($this->stderr.$output, -self::STDERR_LIMIT);

                return;
            }

            $buffer .= $output;

            while (($newline = strpos($buffer, "\n")) !== false) {
                $line = substr($buffer, 0, $newline);
                $buffer = substr($buffer, $newline + 1);
                $started = $this->line($line, $emit) || $started;
            }
        };

        try {
            $result = Process::timeout($limit)
                ->input($plan->toJson())
                ->run([$this->binary, 'run', '--plan', '-'], $watch);
        } catch (ProcessTimedOutException) {
            if ($buffer !== '') {
                $this->line($buffer, $emit);
            }

            throw new RuntimeException(sprintf(
                'heat-load was still running %d seconds in, past the pass’s time budget, and was stopped. What it measured before then has been kept.',
                $limit,
            ));
        } catch (Throwable $e) {
            throw new HeatLoadUnavailable(sprintf('Could not start %s: %s', $this->binary, $e->getMessage()), 0, $e);
        }

        // A fake process (in tests) or a buffered run hands the output over at the end rather than
        // through the callback; read whatever has not been read yet.
        if (! $started && $buffer === '' && $result->output() !== '') {
            $buffer = $result->output();
        }

        foreach (explode("\n", $buffer) as $line) {
            $started = $this->line($line, $emit) || $started;
        }

        $exitCode = (int) $result->exitCode();

        if ($this->stderr === '') {
            $this->stderr = substr($result->errorOutput(), -self::STDERR_LIMIT);
        }

        if (! $started) {
            throw new HeatLoadUnavailable(sprintf(
                'heat-load exited with code %d before running anything%s',
                $exitCode,
                $this->stderrSummary(),
            ));
        }

        if ($exitCode !== 0) {
            throw new RuntimeException(sprintf('heat-load exited with code %d%s', $exitCode, $this->stderrSummary()));
        }
    }

    /**
     * Hands one line on, if it is an event. Returns whether it was the `start` line.
     */
    private function line(string $line, callable $emit): bool
    {
        $line = trim($line);

        if ($line === '') {
            return false;
        }

        $event = json_decode($line, true);

        if (! is_array($event) || ! isset($event['type']) || ! is_string($event['type'])) {
            $this->invalidLines++;

            return false;
        }

        if ($event['type'] === 'start') {
            $this->version = isset($event['heatLoad']) && is_string($event['heatLoad']) && $event['heatLoad'] !== ''
                ? $event['heatLoad']
                : null;
        }

        $emit($event);

        return $event['type'] === 'start';
    }

    private function stderrSummary(): string
    {
        $stderr = trim($this->stderr);

        if ($stderr === '') {
            return '.';
        }

        $lines = array_slice(array_values(array_filter(array_map('trim', explode("\n", $stderr)))), -3);

        return ': '.mb_substr(implode(' ', $lines), 0, 400);
    }

    private static function fileName(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'heat-load.exe' : 'heat-load';
    }
}

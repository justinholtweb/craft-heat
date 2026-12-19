<?php

namespace justinholtweb\heat\measure\drivers;

use justinholtweb\heat\measure\Plan;

/**
 * Runs a plan through the `heat-load` binary.
 *
 * Spawned with `proc_open()` and an argv array, so no shell ever sees an argument. The plan goes in
 * on stdin — never on the command line, where any user on the box can read it in the process
 * list, and never in a temporary file, which outlives a crash — because it carries signed probe
 * tokens and a throwaway password. Results come back as JSON Lines on stdout; stderr is kept only
 * to explain a failure.
 *
 * There is a hard limit on how long the binary may take: the plan's own time budget plus thirty
 * seconds. `heat-load` enforces the budget itself, so the limit only ever bites when something is
 * wrong — and a measurement pass that hangs a queue worker forever is worse than one that stops.
 */
final class BinaryDriver implements Driver
{
    /** Seconds allowed beyond the plan's own time budget before the binary is stopped. */
    public const GRACE_SECONDS = 30;

    /** How much of stderr to keep for an error message. */
    private const STDERR_LIMIT = 4096;

    private ?string $version = null;
    private string $stderr = '';
    private int $invalidLines = 0;

    /**
     * @param string $binary Absolute path to an executable `heat-load`.
     * @param int $graceSeconds Seconds allowed past the plan's time budget. Only tests change it.
     */
    public function __construct(
        public readonly string $binary,
        private readonly int $graceSeconds = self::GRACE_SECONDS,
    ) {
    }

    public function name(): string
    {
        return $this->version !== null ? 'heat-load ' . $this->version : 'heat-load';
    }

    /** Lines of stdout that were not JSON, which a well-behaved binary never writes. */
    public function invalidLines(): int
    {
        return $this->invalidLines;
    }

    /**
     * Whether this PHP may spawn processes at all. `proc_open` is commonly listed in
     * `disable_functions` on shared hosting, and PHP 8 reports a disabled function as missing.
     */
    public static function procOpenAvailable(): bool
    {
        return function_exists('proc_open') && function_exists('proc_get_status');
    }

    /**
     * Finds the binary.
     *
     * An explicitly configured path is the only candidate when there is one: quietly using a
     * different binary from the one somebody named would make the setting a suggestion. Otherwise
     * `HEAT_LOAD_BINARY`, then the project's `vendor/bin`, then the `PATH`. Only an existing,
     * executable regular file is accepted — not a directory, not a broken link.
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
                $candidates[] = rtrim($vendorBin, '/\\') . DIRECTORY_SEPARATOR . self::fileName();
            }

            foreach (explode(PATH_SEPARATOR, (string)$pathEnv) as $directory) {
                if (trim($directory) !== '') {
                    $candidates[] = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . self::fileName();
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

    public function run(Plan $plan, callable $emit): void
    {
        if (!self::procOpenAvailable()) {
            throw new HeatLoadUnavailable('proc_open() is disabled on this PHP, so heat-load cannot be started.');
        }

        $limit = $plan->limits()['maxRunSeconds'] + $this->graceSeconds;
        $pipes = [];

        $process = @proc_open(
            [$this->binary, 'run', '--plan', '-'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            throw new HeatLoadUnavailable(sprintf('Could not start %s.', $this->binary));
        }

        $this->version = null;
        $this->stderr = '';
        $this->invalidLines = 0;

        $started = false;
        $buffer = '';
        $exitCode = null;
        $timedOut = false;
        $deadline = microtime(true) + $limit;

        try {
            $this->write($pipes[0], $plan->toJson());
            fclose($pipes[0]);

            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $open = [1 => $pipes[1], 2 => $pipes[2]];

            while ($open !== []) {
                if (microtime(true) >= $deadline) {
                    $timedOut = true;
                    break;
                }

                $read = array_values($open);
                $write = null;
                $except = null;

                if (@stream_select($read, $write, $except, 1) === false) {
                    break;
                }

                foreach ($open as $index => $stream) {
                    $chunk = fread($stream, 65536);

                    if ($chunk !== false && $chunk !== '') {
                        if ($index === 1) {
                            $buffer .= $chunk;

                            while (($newline = strpos($buffer, "\n")) !== false) {
                                $line = substr($buffer, 0, $newline);
                                $buffer = substr($buffer, $newline + 1);
                                $started = $this->line($line, $emit) || $started;
                            }
                        } else {
                            $this->stderr = substr($this->stderr . $chunk, -self::STDERR_LIMIT);
                        }
                    }

                    if (feof($stream)) {
                        fclose($stream);
                        unset($open[$index]);
                    }
                }
            }

            if ($buffer !== '') {
                $started = $this->line($buffer, $emit) || $started;
            }
        } finally {
            foreach ([1, 2] as $index) {
                if (isset($pipes[$index]) && is_resource($pipes[$index])) {
                    fclose($pipes[$index]);
                }
            }

            if ($timedOut) {
                $this->terminate($process);
            }

            $exitCode = $this->close($process);
        }

        if ($timedOut) {
            throw new \RuntimeException(sprintf(
                'heat-load was still running %d seconds in, past the pass’s time budget, and was stopped. What it measured before then has been kept.',
                $limit,
            ));
        }

        if (!$started) {
            throw new HeatLoadUnavailable(sprintf(
                'heat-load exited with code %d before running anything%s',
                $exitCode,
                $this->stderrSummary(),
            ));
        }

        if ($exitCode !== 0) {
            throw new \RuntimeException(sprintf('heat-load exited with code %d%s', $exitCode, $this->stderrSummary()));
        }
    }

    /**
     * Handles one line of stdout. Returns whether it was the `start` event.
     *
     * @param callable(array<string, mixed>): void $emit
     */
    private function line(string $line, callable $emit): bool
    {
        $line = trim($line);

        if ($line === '') {
            return false;
        }

        $event = json_decode($line, true);

        if (!is_array($event) || !isset($event['type']) || !is_string($event['type'])) {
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

    /**
     * @param resource $stream
     */
    private function write($stream, string $data): void
    {
        $written = 0;
        $length = strlen($data);

        while ($written < $length) {
            $bytes = fwrite($stream, substr($data, $written));

            if ($bytes === false || $bytes === 0) {
                throw new HeatLoadUnavailable('heat-load stopped reading its plan' . $this->stderrSummary());
            }

            $written += $bytes;
        }
    }

    /**
     * @param resource $process
     */
    private function terminate($process): void
    {
        @proc_terminate($process, 15);

        $until = microtime(true) + 2;

        while (microtime(true) < $until) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                return;
            }

            usleep(50000);
        }

        @proc_terminate($process, 9);
    }

    /**
     * Waits for the process and returns its exit code.
     *
     * Read through `proc_get_status()` rather than taken from `proc_close()`, which reports -1 once
     * anything else has observed the exit.
     *
     * @param resource $process
     */
    private function close($process): int
    {
        $code = -1;

        while (true) {
            $status = proc_get_status($process);

            if (!$status['running']) {
                $code = (int)$status['exitcode'];
                break;
            }

            usleep(20000);
        }

        $closed = proc_close($process);

        return $code !== -1 ? $code : $closed;
    }

    private function stderrSummary(): string
    {
        $stderr = trim($this->stderr);

        if ($stderr === '') {
            return '.';
        }

        $lines = array_slice(array_filter(array_map('trim', explode("\n", $stderr))), -3);

        return ': ' . mb_substr(implode(' ', $lines), 0, 400);
    }

    private static function fileName(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'heat-load.exe' : 'heat-load';
    }
}

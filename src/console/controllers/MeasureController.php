<?php

namespace justinholtweb\heat\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\heat\measure\Plan;
use justinholtweb\heat\models\MeasurementRun;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\Plugin;
use justinholtweb\heat\web\Probe;
use Throwable;
use yii\console\ExitCode;

/**
 * Measures what a request costs on this machine.
 *
 * The command to run over SSH on the box you actually care about. A pass is sequential and small —
 * a few dozen requests — so it is safe to run against a live site, which is the point: a cost
 * measured on a laptop and a projection configured for production are each reasonable and together
 * meaningless.
 *
 * It can also hand the sending to another machine: `plan` writes down what to request for
 * `heat-load` to run anywhere, and `ingest` reads the results back and finishes the pass here.
 */
class MeasureController extends Controller
{
    /** Store the resulting projection as a run once the pass finishes. */
    public bool $save = false;

    /** Skip the confirmation prompt. */
    public bool $force = false;

    /** Which client sends the requests: auto, binary (heat-load) or php. Defaults to the setting. */
    public ?string $driver = null;

    /** Where to write the plan. */
    public string $out = 'heat-plan.json';

    /** Seconds the plan stays valid, up to 3600. */
    public int $ttl = Probe::TTL_SECONDS;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'plan' => ['out', 'ttl', 'force'],
            'ingest' => ['save', 'force'],
            'forget' => [],
            default => ['save', 'force', 'driver'],
        });
    }

    public function beforeAction($action): bool
    {
        // https://no-color.org — colour is decoration here, never the only carrier of meaning, so
        // switching it off costs nothing.
        if (getenv('NO_COLOR') !== false && getenv('NO_COLOR') !== '') {
            $this->color = false;
        }

        return parent::beforeAction($action);
    }

    /**
     * Measures each scenario and stores the costs, so every later projection uses them.
     */
    public function actionIndex(): int
    {
        $plugin = Plugin::getInstance();

        $drivers = [Settings::LOAD_GENERATOR_AUTO, Settings::LOAD_GENERATOR_BINARY, Settings::LOAD_GENERATOR_PHP];

        if ($this->driver !== null && !in_array($this->driver, $drivers, true)) {
            $this->stderr(sprintf('--driver must be one of %s.', implode(', ', $drivers)) . PHP_EOL, Console::FG_RED);

            return ExitCode::USAGE;
        }

        if (!$this->force && !$this->confirm('Heat will send a few dozen sequential requests to this site, and create and delete a throwaway account. Continue?', true)) {
            return ExitCode::OK;
        }

        $this->stdout(PHP_EOL);

        try {
            $run = $plugin->measure->run($this->progress(), $this->driver);
        } catch (Throwable $e) {
            $this->stderr(PHP_EOL . 'Error: ' . $e->getMessage() . PHP_EOL . PHP_EOL, Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        return $this->finish($run);
    }

    /**
     * Writes a measurement plan for `heat-load` to run from another machine.
     *
     * The honest place for a load generator is somewhere other than the machine it is measuring.
     * This creates the throwaway account, signs tokens valid for --ttl seconds, and writes all of it
     * to a file only its owner can read. Run the file with `heat-load run`, then bring the results
     * back with `heat/measure/ingest`.
     */
    public function actionPlan(): int
    {
        $plugin = Plugin::getInstance();

        if ($this->ttl < 60 || $this->ttl > Plan::MAX_TTL_SECONDS) {
            $this->stderr(sprintf('--ttl must be between 60 and %d seconds.', Plan::MAX_TTL_SECONDS) . PHP_EOL, Console::FG_RED);

            return ExitCode::USAGE;
        }

        if (!$this->force && !$this->confirm('Heat will create a throwaway account for the plan to sign in as. It expires with the plan, and is deleted when the results are ingested or shortly after it expires. Continue?', true)) {
            return ExitCode::OK;
        }

        try {
            $result = $plugin->measure->plan($this->ttl);
            $this->writePrivately($this->out, $result['plan']->toJson(true) . PHP_EOL);
        } catch (Throwable $e) {
            $this->stderr(PHP_EOL . 'Error: ' . $e->getMessage() . PHP_EOL . PHP_EOL, Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $plan = $result['plan'];

        $this->stdout(PHP_EOL . sprintf(
            'Wrote plan %s to %s. It expires at %s UTC.',
            $plan->id(),
            $this->out,
            $plan->expiresAt()->format('Y-m-d H:i'),
        ) . PHP_EOL, Console::BOLD);

        foreach ($result['warnings'] as $warning) {
            $this->stdout('  · ' . $this->wrap($warning, 4) . PHP_EOL, Console::FG_YELLOW);
        }

        $this->heading('Run it');
        $this->stdout(sprintf('  heat-load run --plan %s --out results.jsonl', escapeshellarg($this->out)) . PHP_EOL);

        $this->heading('Then bring the results back');
        $this->stdout('  craft heat/measure/ingest results.jsonl --save' . PHP_EOL);

        $this->heading('Keep the file to yourself');
        $this->stdout('  ' . $this->wrap(
            sprintf(
                'Warning: the plan holds the password of a throwaway account on this site and signed measurement tokens. The account and the tokens expire at %s UTC. After that the account can’t sign in, and it is deleted shortly afterwards — by a queued job, or by garbage collection if the queue isn’t running. Ingesting the results deletes it straight away. Until then treat the file like any other credential: copy it over SSH, not a chat window, and delete it afterwards.',
                $plan->expiresAt()->format('Y-m-d H:i:s'),
            ),
            2,
        ) . PHP_EOL . PHP_EOL, Console::FG_YELLOW);

        return ExitCode::OK;
    }

    /**
     * Reads the results of a remote `heat-load run` and finishes the pass here.
     *
     * Only results for a plan this site issued, and that has not expired, are accepted. The plan's
     * throwaway account is deleted, the editor and queue probes run in-process (Pro), and the costs
     * are stored exactly as `heat/measure` stores them.
     *
     * @param string $file The results file, or `-` to read standard input.
     */
    public function actionIngest(string $file): int
    {
        $plugin = Plugin::getInstance();

        $handle = $file === '-' ? STDIN : @fopen($file, 'rb');

        if ($handle === false) {
            $this->stderr(sprintf('Could not read %s.', $file) . PHP_EOL, Console::FG_RED);

            return ExitCode::NOINPUT;
        }

        if (!$this->force && $plugin->isPro() && !$this->confirm('Heat will finish the pass here, timing an entry save and a queue job in-process. Continue?', true)) {
            return ExitCode::OK;
        }

        $lines = (static function($handle) {
            while (($line = fgets($handle)) !== false) {
                yield $line;
            }
        })($handle);

        try {
            $run = $plugin->measure->ingest($lines, $this->progress());
        } catch (Throwable $e) {
            $this->stderr(PHP_EOL . 'Error: ' . $e->getMessage() . PHP_EOL . PHP_EOL, Console::FG_RED);

            return ExitCode::DATAERR;
        } finally {
            if ($file !== '-') {
                fclose($handle);
            }
        }

        return $this->finish($run);
    }

    /**
     * Stores the costs, prints them, and keeps the projection when asked to.
     */
    private function finish(MeasurementRun $run): int
    {
        $plugin = Plugin::getInstance();

        $plugin->costs->store($run);

        $this->renderRun($run);

        if ($this->save) {
            $projection = $plugin->capacity->project();
            $stored = $plugin->runs->record(
                $projection,
                sprintf('%s, measured', $projection->workload->label),
                $plugin->getSettings()->defaultMix,
                $plugin->machine->report(),
                $plugin->machine->findings(),
            );

            $this->stdout(sprintf('Saved as run #%d.', $stored->id) . PHP_EOL, Console::FG_GREY);
        }

        $this->stdout(PHP_EOL . 'Run `craft heat/capacity` to see what this means at scale.' . PHP_EOL . PHP_EOL, Console::FG_GREY);

        return ExitCode::OK;
    }

    /**
     * Clears the measured costs, so projections fall back to estimates.
     */
    public function actionForget(): int
    {
        $cleared = Plugin::getInstance()->costs->clear();

        $this->stdout(sprintf('Cleared %d measured cost(s).', $cleared) . PHP_EOL);

        return ExitCode::OK;
    }

    private function renderRun(MeasurementRun $run): void
    {
        $this->heading('Measured');

        $this->stdout(sprintf(
            '  %-26s %9s %9s %9s %9s %8s %8s%s',
            'scenario', 'wall', 'cpu', 'database', 'blocked', 'queries', 'memory',
            PHP_EOL,
        ), Console::FG_GREY);

        foreach ($run->costs as $key => $cost) {
            $spread = $run->spreads[$key] ?? null;

            $this->stdout(sprintf(
                '  %-26s %9s %9s %9s %9s %8s %8s%s',
                $cost->label,
                $this->ms($cost->wallMs),
                $cost->bypassesPhp ? '—' : $this->ms($cost->cpuMs()),
                $cost->bypassesPhp ? '—' : $this->ms($cost->dbMs),
                $cost->bypassesPhp ? '—' : $this->ms($cost->externalMs),
                $cost->bypassesPhp ? '—' : (string)$cost->queries,
                $cost->bypassesPhp ? '—' : number_format($cost->memoryMb, 0) . 'MB',
                PHP_EOL,
            ), $cost->bypassesPhp ? Console::FG_GREEN : Console::FG_YELLOW);

            if ($spread !== null) {
                $this->stdout(sprintf(
                    '  %-26s %9s %9s   %d samples, %d failed%s%s',
                    '  p50 / p95',
                    $this->ms($spread['p50']),
                    $this->ms($spread['p95']),
                    $spread['usable'],
                    $spread['failed'],
                    $spread['proxied'] > 0 ? sprintf(', %d served ahead of PHP', $spread['proxied']) : '',
                    PHP_EOL,
                ), Console::FG_GREY);
            }
        }

        $this->stdout(PHP_EOL . sprintf(
            '  A bare Craft request costs %s before your templates do anything.%s',
            $this->ms($run->requestFloorMs),
            PHP_EOL,
        ), Console::BOLD);

        $this->stdout(sprintf(
            '  %d requests in %s, sent by %s.%s',
            $run->requests,
            number_format($run->durationSeconds, 1) . 's',
            $run->client === MeasurementRun::CLIENT_PHP ? 'the built-in PHP client' : $run->client,
            PHP_EOL,
        ), Console::FG_GREY);

        if ($run->notes !== []) {
            $this->heading('What that means');

            foreach ($run->notes as $note) {
                $this->stdout('  · ', Console::FG_YELLOW);
                $this->stdout($this->wrap($note, 4) . PHP_EOL . PHP_EOL);
            }
        }

        if ($run->skipped !== []) {
            $this->heading('Not measured');

            foreach ($run->skipped as $skip) {
                $this->stdout('  · ', Console::FG_GREY);
                $this->stdout($this->wrap($skip, 4) . PHP_EOL . PHP_EOL, Console::FG_GREY);
            }
        }
    }

    /**
     * @return callable(string, string): void
     */
    private function progress(): callable
    {
        return function(string $scenario, string $message) {
            $this->stdout('  · ', Console::FG_GREY);
            $this->stdout($message . PHP_EOL);
        };
    }

    /**
     * Writes a file only its owner can read, setting the mode before any secret reaches it.
     */
    private function writePrivately(string $path, string $contents): void
    {
        $previous = umask(0077);

        try {
            if (!touch($path)) {
                throw new \RuntimeException(sprintf('Could not write %s.', $path));
            }

            // An existing file keeps its old mode through touch(), so set it explicitly as well.
            if (!chmod($path, 0600)) {
                throw new \RuntimeException(sprintf('Could not make %s private, so the plan was not written to it.', $path));
            }

            if (file_put_contents($path, $contents, LOCK_EX) === false) {
                throw new \RuntimeException(sprintf('Could not write %s.', $path));
            }
        } finally {
            umask($previous);
        }
    }

    private function ms(float $value): string
    {
        return $value >= 1000
            ? number_format($value / 1000, 2) . 's'
            : number_format($value, $value < 10 ? 1 : 0) . 'ms';
    }

    private function heading(string $text): void
    {
        $this->stdout(PHP_EOL . $text . PHP_EOL, Console::BOLD, Console::FG_CYAN);
        $this->stdout(str_repeat('─', min(78, max(20, strlen($text)))) . PHP_EOL, Console::FG_GREY);
    }

    private function wrap(string $text, int $indent): string
    {
        return str_replace("\n", "\n" . str_repeat(' ', $indent), wordwrap($text, max(40, 96 - $indent)));
    }
}

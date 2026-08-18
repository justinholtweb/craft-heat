<?php

namespace justinholtweb\heat\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use justinholtweb\heat\models\MeasurementRun;
use justinholtweb\heat\Plugin;
use Throwable;
use yii\console\ExitCode;

/**
 * Measures what a request costs on this machine.
 *
 * The command to run over SSH on the box you actually care about. A pass is sequential and small —
 * a few dozen requests — so it is safe to run against a live site, which is the point: a cost
 * measured on a laptop and a projection configured for production are each reasonable and together
 * meaningless.
 */
class MeasureController extends Controller
{
    /** Store the resulting projection as a run once the pass finishes. */
    public bool $save = false;

    /** Skip the confirmation prompt. */
    public bool $force = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['save', 'force']);
    }

    /**
     * Measures each scenario and stores the costs, so every later projection uses them.
     */
    public function actionIndex(): int
    {
        $plugin = Plugin::getInstance();

        if (!$this->force && !$this->confirm('Heat will send a few dozen sequential requests to this site, and create and delete a throwaway account. Continue?', true)) {
            return ExitCode::OK;
        }

        $this->stdout(PHP_EOL);

        try {
            $run = $plugin->measure->run(function(string $scenario, string $message) {
                $this->stdout('  · ', Console::FG_GREY);
                $this->stdout($message . PHP_EOL);
            });
        } catch (Throwable $e) {
            $this->stderr(PHP_EOL . $e->getMessage() . PHP_EOL . PHP_EOL, Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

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
            '  %d requests in %s.%s',
            $run->requests,
            number_format($run->durationSeconds, 1) . 's',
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

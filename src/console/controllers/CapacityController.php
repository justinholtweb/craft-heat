<?php

namespace justinholtweb\heat\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\Json;
use justinholtweb\heat\capacity\Projection;
use justinholtweb\heat\capacity\ProjectionRow;
use justinholtweb\heat\capacity\Verdict;
use justinholtweb\heat\helpers\Presenter;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\Plugin;
use yii\console\ExitCode;

/**
 * Answers "how many people can this take?" from the command line.
 *
 * Useful in its own right, and useful for a reason beyond convenience: it runs against the machine
 * it is executed on, so running it on the production host over SSH gives an answer about production
 * rather than about somebody's laptop — which is otherwise the single largest source of wrong
 * capacity numbers.
 */
class CapacityController extends Controller
{
    /** Traffic mix to project. One of the keys from `heat/capacity/mixes`. */
    public ?string $mix = null;

    /** Override the concurrent PHP request limit rather than probing for it. */
    public ?int $workers = null;

    /** Override the core count available to the web tier. */
    public ?float $cores = null;

    /** Override the megabytes of RAM the worker pool may use. */
    public ?float $memory = null;

    /** Override the database connection limit. */
    public ?int $connections = null;

    /** Seconds a visitor pauses between page views. */
    public ?float $think = null;

    /** Comma-separated user counts to project, instead of the default ladder. */
    public ?string $users = null;

    /** Store the result as a run. */
    public bool $save = false;

    /** Emit JSON instead of a table. */
    public bool $json = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), [
            'mix', 'workers', 'cores', 'memory', 'connections', 'think', 'users', 'save', 'json',
        ]);
    }

    public function beforeAction($action): bool
    {
        // https://no-color.org — every verdict is a word as well as a colour, so nothing is lost.
        if (getenv('NO_COLOR') !== false && getenv('NO_COLOR') !== '') {
            $this->color = false;
        }

        return parent::beforeAction($action);
    }

    /**
     * Projects how the site behaves as the number of simultaneous visitors grows.
     */
    public function actionIndex(): int
    {
        $plugin = Plugin::getInstance();

        $mix = $this->mix ?? $plugin->getSettings()->defaultMix;

        $projection = $plugin->capacity->projectFor(
            $mix,
            $this->ladder(),
            $this->think,
            array_filter([
                'phpWorkers' => $this->workers,
                'cpuCores' => $this->cores,
                'availableMemoryMb' => $this->memory,
                'dbMaxConnections' => $this->connections,
            ], static fn($value): bool => $value !== null && $value > 0),
        );
        $workload = $projection->workload;

        if ($this->json) {
            $provenance = $plugin->costs->provenance();

            $this->stdout(Json::encode(Presenter::capacityJson(
                $projection,
                $plugin->capacity->mixOrDefault($mix),
                $provenance['measuredAt'],
                $provenance['client'],
                $plugin->capacity->contextWarnings(),
            ), JSON_PRETTY_PRINT) . PHP_EOL);
        } else {
            $this->renderProjection($projection);
        }

        if ($this->save) {
            $run = $plugin->runs->record(
                $projection,
                sprintf('%s, from the console', $workload->label),
                $mix,
                $plugin->machine->report(),
                $plugin->machine->findings(),
            );

            $this->stdout(PHP_EOL . sprintf('Saved as run #%d.', $run->id) . PHP_EOL, Console::FG_GREY);
        }

        return ExitCode::OK;
    }

    /**
     * Lists the traffic mixes available to project.
     */
    public function actionMixes(): int
    {
        foreach (Presets::mixes() as $key => $label) {
            $this->stdout(str_pad($key, 12), Console::FG_YELLOW);
            $this->stdout($label . PHP_EOL);

            $shares = Presets::workload($key)->shares();

            foreach ($shares as $scenario => $share) {
                $this->stdout(sprintf('  %5d%%  %s', (int)round($share * 100), $scenario) . PHP_EOL, Console::FG_GREY);
            }

            $this->stdout(PHP_EOL);
        }

        return ExitCode::OK;
    }

    /**
     * Shows what Heat can read about this machine, and what it had to guess.
     */
    public function actionMachine(): int
    {
        $plugin = Plugin::getInstance();
        $resources = $plugin->machine->resources();

        $this->heading('This machine');

        foreach ($resources->notes as $note) {
            $this->stdout('  ' . $note . PHP_EOL);
        }

        $guessed = $resources->guessedFields();

        if ($guessed !== []) {
            $this->stdout(PHP_EOL . '  Not read from the machine: ' . implode(', ', $guessed) . PHP_EOL, Console::FG_YELLOW);
        }

        $findings = $plugin->machine->findings();

        if ($findings !== []) {
            $this->heading('Configuration');

            foreach ($findings as $finding) {
                $this->stdout('  ' . strtoupper($finding['level']) . '  ', match ($finding['level']) {
                    'critical' => Console::FG_RED,
                    'warning' => Console::FG_YELLOW,
                    default => Console::FG_GREY,
                });
                $this->stdout($this->wrap($finding['message'], 10) . PHP_EOL);
            }
        }

        return ExitCode::OK;
    }

    private function renderProjection(Projection $projection): void
    {
        $bottleneck = $projection->bottleneck();

        $this->heading('Ceiling');

        $this->stdout(sprintf(
            '  %s requests per second, %s.%s',
            is_finite($projection->maxThroughput) ? number_format($projection->maxThroughput, 1) : 'unlimited',
            $bottleneck !== null ? 'limited by ' . $bottleneck->center->phrase() : 'with nothing to limit it',
            PHP_EOL,
        ), Console::BOLD);

        foreach ($projection->bottlenecks as $index => $item) {
            $this->stdout(sprintf(
                '  %d. %-22s %10s rps   %s%s',
                $item->rank,
                $item->label(),
                is_finite($item->ceiling()) ? number_format($item->ceiling(), 1) : '—',
                $item->center->capacityNote,
                PHP_EOL,
            ), $index === 0 ? Console::FG_YELLOW : Console::FG_GREY);
        }

        $this->heading(sprintf('%s — %s', $projection->workload->label, $projection->isMeasured() ? 'measured' : 'estimated costs'));

        $this->stdout(sprintf(
            '  %8s  %8s  %6s  %9s  %9s  %8s  %s%s',
            'visitors', 'req/s', 'util', 'p50', 'p95', 'in flight', 'verdict',
            PHP_EOL,
        ), Console::FG_GREY);

        foreach ($projection->rows as $row) {
            $this->stdout(sprintf(
                '  %8s  %8s  %5d%%  %9s  %9s  %8s  %s%s',
                number_format($row->users),
                number_format($row->throughput, 1),
                (int)round($row->utilization * 100),
                $this->duration($row->p50Seconds),
                $this->duration($row->p95Seconds),
                is_finite($row->inFlight) ? number_format($row->inFlight, 1) : '—',
                $row->verdict->label(),
                PHP_EOL,
            ), $this->color($row));
        }

        $this->stdout(PHP_EOL);
        $this->stdout(sprintf(
            '  Comfortable up to %s simultaneous visitors%s%s',
            number_format($projection->comfortableUsers),
            $projection->breakingUsers !== null
                ? sprintf('; falling over by %s.', number_format($projection->breakingUsers))
                : '.',
            PHP_EOL,
        ), Console::BOLD);

        if ($bottleneck !== null) {
            $this->heading($bottleneck->title);
            $this->stdout('  ' . $this->wrap($bottleneck->summary, 2) . PHP_EOL . PHP_EOL);

            foreach ($bottleneck->steps as $step) {
                $this->stdout('  · ', Console::FG_YELLOW);
                $this->stdout($this->wrap($step, 4) . PHP_EOL . PHP_EOL);
            }
        }

        if ($projection->warnings !== []) {
            $this->heading('Trust these numbers less because');

            foreach ($projection->warnings as $warning) {
                $this->stdout('  ! ', Console::FG_RED);
                $this->stdout($this->wrap($warning, 4) . PHP_EOL . PHP_EOL);
            }
        }

        $this->heading('Assumptions');

        foreach ($projection->assumptions as $assumption) {
            $this->stdout('  · ', Console::FG_GREY);
            $this->stdout($this->wrap($assumption, 4) . PHP_EOL, Console::FG_GREY);
        }

        $this->stdout(PHP_EOL);
    }

    /** @return list<int>|null */
    private function ladder(): ?array
    {
        if ($this->users === null || trim($this->users) === '') {
            return null;
        }

        $counts = array_values(array_filter(
            array_map(static fn(string $part): int => (int)trim($part), explode(',', $this->users)),
            static fn(int $count): bool => $count > 0,
        ));

        return $counts === [] ? null : $counts;
    }

    private function color(ProjectionRow $row): int
    {
        return match ($row->verdict) {
            Verdict::Ok => Console::FG_GREEN,
            Verdict::Queueing => Console::FG_YELLOW,
            Verdict::Failing => Console::FG_RED,
        };
    }

    private function duration(float $seconds): string
    {
        if (!is_finite($seconds)) {
            return '—';
        }

        return $seconds >= 1
            ? number_format($seconds, 2) . 's'
            : number_format($seconds * 1000, 0) . 'ms';
    }

    private function heading(string $text): void
    {
        $this->stdout(PHP_EOL . $text . PHP_EOL, Console::BOLD, Console::FG_CYAN);
        $this->stdout(str_repeat('─', min(78, max(20, strlen($text)))) . PHP_EOL, Console::FG_GREY);
    }

    /** Wraps prose to the terminal, indenting continuation lines so lists stay readable. */
    private function wrap(string $text, int $indent): string
    {
        return str_replace("\n", "\n" . str_repeat(' ', $indent), wordwrap($text, max(40, 96 - $indent)));
    }
}

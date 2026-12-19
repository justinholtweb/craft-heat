<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Heat\Capacity\Projection;
use JustinHoltWeb\Heat\Capacity\ProjectionRow;
use JustinHoltWeb\Heat\Capacity\Verdict;
use JustinHoltWeb\Heat\Console\Concerns\WritesReports;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Services\Capacity;
use JustinHoltWeb\Heat\Services\Costs;
use JustinHoltWeb\Heat\Services\Machine;
use JustinHoltWeb\Heat\Services\Runs;
use JustinHoltWeb\Heat\Support\Presenter;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Answers "how many people can this take?" from the command line.
 *
 * Useful in its own right, and useful for a reason beyond convenience: it runs against the machine
 * it is executed on, so running it on the production host over SSH gives an answer about production
 * rather than about somebody's laptop — which is otherwise the single largest source of wrong
 * capacity numbers.
 *
 * `--json` prints what Heat 5's `heat/capacity --json` prints, key for key — every legacy
 * `Projection::toArray()` key plus the Presenter's — because `heat-load validate --projection` reads
 * it, from either version.
 */
class CapacityCommand extends Command
{
    use CraftCommand;
    use WritesReports;

    #[\Override]
    protected $signature = 'heat:capacity
        {--mix= : Traffic mix to project (see heat:capacity:mixes)}
        {--workers= : Concurrent PHP requests to model instead of the probed number}
        {--cores= : Cores available to the web tier}
        {--memory= : Megabytes of RAM the worker pool may use}
        {--connections= : Database connection limit}
        {--think= : Seconds a visitor pauses between page views}
        {--users= : Comma-separated visitor counts to project, instead of the default ladder}
        {--save : Store the result as a run}
        {--json : Print JSON instead of a table}';

    #[\Override]
    protected $description = 'Projects how the site behaves as the number of simultaneous visitors grows.';

    /** The Craft 5 command and its default action. */
    #[\Override]
    protected $aliases = ['heat/capacity', 'heat/capacity/index'];

    public function handle(Capacity $capacity, Costs $costs, Machine $machine, Runs $runs): int
    {
        $mix = $this->option('mix');
        $mix = is_string($mix) && $mix !== '' ? $mix : null;

        if ($mix !== null && ! array_key_exists($mix, Presets::mixes())) {
            $this->error(sprintf('Unknown mix “%s”. `php artisan heat:capacity:mixes` lists them.', $mix));

            return self::INVALID;
        }

        $think = $this->option('think');

        $projection = $capacity->projectFor(
            $mix,
            $this->ladder(),
            is_numeric($think) && (float) $think >= 0 ? (float) $think : null,
            array_filter([
                'phpWorkers' => self::number($this->option('workers'), true),
                'cpuCores' => self::number($this->option('cores')),
                'availableMemoryMb' => self::number($this->option('memory')),
                'dbMaxConnections' => self::number($this->option('connections'), true),
            ], static fn ($value): bool => $value !== null && $value > 0),
        );

        if ($this->option('json')) {
            $provenance = $costs->provenance();

            $this->line((string) json_encode(Presenter::capacityJson(
                $projection,
                $capacity->mix($mix),
                $provenance['measuredAt'],
                $provenance['client'],
                $capacity->contextWarnings(),
            ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), verbosity: null);
        } else {
            $this->renderProjection($projection);
        }

        if ($this->option('save')) {
            $run = $runs->record(
                $projection,
                sprintf('%s, from the console', $projection->workload->label),
                $capacity->mix($mix),
                $machine->report(),
                $machine->findings(),
            );

            $this->newLine();
            $this->line(sprintf('<fg=gray>Saved as run #%d.</>', $run->id));
        }

        return self::SUCCESS;
    }

    private function renderProjection(Projection $projection): void
    {
        $bottleneck = $projection->bottleneck();

        $this->heading('Ceiling');

        $this->line(sprintf(
            '<options=bold>  %s requests per second, %s.</>',
            is_finite($projection->maxThroughput) ? number_format($projection->maxThroughput, 1) : 'unlimited',
            $bottleneck !== null ? 'limited by '.OutputFormatter::escape($bottleneck->center->phrase()) : 'with nothing to limit it',
        ));

        foreach ($projection->bottlenecks as $index => $item) {
            $this->line(sprintf(
                '  <fg=%s>%d. %-22s %10s rps   %s</>',
                $index === 0 ? 'yellow' : 'gray',
                $item->rank,
                OutputFormatter::escape($item->label()),
                is_finite($item->ceiling()) ? number_format($item->ceiling(), 1) : '—',
                OutputFormatter::escape($item->center->capacityNote),
            ));
        }

        $this->heading(sprintf('%s — %s', $projection->workload->label, $projection->isMeasured() ? 'measured' : 'estimated costs'));

        $this->line(sprintf(
            '<fg=gray>  %8s  %8s  %6s  %9s  %9s  %8s  %s</>',
            'visitors', 'req/s', 'util', 'p50', 'p95', 'in flight', 'verdict',
        ));

        foreach ($projection->rows as $row) {
            $this->line(sprintf(
                '  <fg=%s>%8s  %8s  %5d%%  %9s  %9s  %8s  %s</>',
                $this->colour($row),
                number_format($row->users),
                number_format($row->throughput, 1),
                (int) round($row->utilization * 100),
                $this->duration($row->p50Seconds),
                $this->duration($row->p95Seconds),
                is_finite($row->inFlight) ? number_format($row->inFlight, 1) : '—',
                $row->verdict->label(),
            ));
        }

        $this->newLine();
        $this->line(sprintf(
            '<options=bold>  Comfortable up to %s simultaneous visitors%s</>',
            number_format($projection->comfortableUsers),
            $projection->breakingUsers !== null
                ? sprintf('; falling over by %s.', number_format($projection->breakingUsers))
                : '.',
        ));

        if ($bottleneck !== null) {
            $this->heading($bottleneck->title);
            $this->line('  '.OutputFormatter::escape($this->wrap($bottleneck->summary, 2)));
            $this->newLine();

            foreach ($bottleneck->steps as $step) {
                $this->bullet('·', $step, 'yellow');
                $this->newLine();
            }
        }

        if ($projection->warnings !== []) {
            $this->heading('Trust these numbers less because');

            foreach ($projection->warnings as $warning) {
                $this->bullet('!', $warning, 'red');
                $this->newLine();
            }
        }

        $this->heading('Assumptions');

        foreach ($projection->assumptions as $assumption) {
            $this->bullet('·', $assumption);
        }

        $this->newLine();
    }

    /** @return list<int>|null */
    private function ladder(): ?array
    {
        $users = $this->option('users');

        if (! is_string($users) || trim($users) === '') {
            return null;
        }

        $counts = array_values(array_filter(
            array_map(static fn (string $part): int => (int) trim($part), explode(',', $users)),
            static fn (int $count): bool => $count > 0,
        ));

        return $counts === [] ? null : $counts;
    }

    private function colour(ProjectionRow $row): string
    {
        return match ($row->verdict) {
            Verdict::Ok => 'green',
            Verdict::Queueing => 'yellow',
            Verdict::Failing => 'red',
        };
    }

    private function duration(float $seconds): string
    {
        if (! is_finite($seconds)) {
            return '—';
        }

        return $seconds >= 1
            ? number_format($seconds, 2).'s'
            : number_format($seconds * 1000, 0).'ms';
    }

    private static function number(mixed $value, bool $integer = false): int|float|null
    {
        if (! is_numeric($value)) {
            return null;
        }

        return $integer ? (int) $value : (float) $value;
    }
}

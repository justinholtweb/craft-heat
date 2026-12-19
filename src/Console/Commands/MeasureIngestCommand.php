<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Generator;
use Illuminate\Console\Command;
use JustinHoltWeb\Heat\Console\Concerns\WritesReports;
use JustinHoltWeb\Heat\Services\Measure;
use SplFileObject;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Takes the results of a remote `heat-load` run back, and finishes the pass here.
 *
 * Finishing means what it means for a local pass: the plan's throwaway account is destroyed, the
 * editor and queue work is measured in-process on this machine, the costs are stored and every later
 * projection uses them. A report for a plan this site did not issue, or one that has expired, is
 * refused.
 */
class MeasureIngestCommand extends Command
{
    use CraftCommand;
    use WritesReports;

    #[\Override]
    protected $signature = 'heat:measure:ingest
        {file : The JSON Lines heat-load wrote, or - for stdin}
        {--save : Store the resulting projection as a run}';

    #[\Override]
    protected $description = 'Ingests the results of a heat-load run from another machine.';

    #[\Override]
    protected $aliases = ['heat/measure/ingest'];

    public function handle(Measure $measure): int
    {
        $file = (string) $this->argument('file');

        if ($file !== '-' && (! is_file($file) || ! is_readable($file))) {
            $this->error(sprintf('Cannot read %s.', $file));

            return self::INVALID;
        }

        try {
            $run = $measure->ingest(self::lines($file === '-' ? 'php://stdin' : $file), function (string $scenario, string $message): void {
                $this->line('<fg=gray>  ·</> '.OutputFormatter::escape($message));
            });
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $stored = $measure->record($run, (bool) $this->option('save'));

        $this->renderRun($run);

        if ($stored !== null) {
            $this->line(sprintf('<fg=gray>Saved as run #%d.</>', $stored->id));
        }

        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * @return Generator<int, string>
     */
    private static function lines(string $path): Generator
    {
        $handle = new SplFileObject($path, 'r');

        while (! $handle->eof()) {
            $line = $handle->fgets();

            if ($line !== '') {
                yield $line;
            }
        }
    }
}

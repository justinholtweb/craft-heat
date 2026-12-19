<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Heat\Console\Concerns\WritesReports;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Services\Measure;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Measures what a request costs on this machine.
 *
 * The command to run over SSH on the box you actually care about. A pass is sequential and small —
 * a few dozen requests — so it is safe to run against a live site, which is the point: a cost
 * measured on a laptop and a projection configured for production are each reasonable and together
 * meaningless. Run in the console, even the built-in PHP client is not occupying a web worker.
 */
class MeasureCommand extends Command
{
    use CraftCommand;
    use WritesReports;

    #[\Override]
    protected $signature = 'heat:measure
        {--save : Store the resulting projection as a run once the pass finishes}
        {--force : Skip the confirmation prompt}
        {--driver= : auto, binary or php — which client sends this pass, overriding the setting}';

    #[\Override]
    protected $description = 'Measures what a request costs on this site, and stores the costs every later projection uses.';

    /** The Craft 5 command and its default action. */
    #[\Override]
    protected $aliases = ['heat/measure', 'heat/measure/index'];

    public function handle(Measure $measure): int
    {
        $generator = $this->option('driver');

        if ($generator !== null && ! in_array($generator, [Settings::LOAD_GENERATOR_AUTO, Settings::LOAD_GENERATOR_BINARY, Settings::LOAD_GENERATOR_PHP], true)) {
            $this->error('--driver must be auto, binary or php.');

            return self::INVALID;
        }

        if (! $this->option('force') && ! $this->confirm('Heat will send a few dozen sequential requests to this site, and create and delete a throwaway account. Continue?', true)) {
            return self::SUCCESS;
        }

        $this->newLine();

        try {
            $run = $measure->run(function (string $scenario, string $message): void {
                $this->line('<fg=gray>  ·</> '.OutputFormatter::escape($message));
            }, is_string($generator) ? $generator : null);
        } catch (Throwable $e) {
            $this->newLine();
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $stored = $measure->record($run, (bool) $this->option('save'));

        $this->renderRun($run);

        if ($stored !== null) {
            $this->line(sprintf('<fg=gray>Saved as run #%d.</>', $stored->id));
        }

        $this->newLine();
        $this->line('<fg=gray>Run `php artisan heat:capacity` to see what this means at scale.</>');
        $this->newLine();

        return self::SUCCESS;
    }
}

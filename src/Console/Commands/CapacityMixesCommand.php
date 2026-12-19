<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Heat\Data\Presets;

/**
 * Lists the traffic mixes available to project, and what each is made of.
 */
class CapacityMixesCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'heat:capacity:mixes';

    #[\Override]
    protected $description = 'Lists the traffic mixes Heat can project.';

    #[\Override]
    protected $aliases = ['heat/capacity/mixes'];

    public function handle(): int
    {
        foreach (Presets::mixes() as $key => $label) {
            $this->line(sprintf('<fg=yellow>%s</>%s', str_pad($key, 12), $label));

            foreach (Presets::workload($key)->shares() as $scenario => $share) {
                $this->line(sprintf('<fg=gray>  %5d%%  %s</>', (int) round($share * 100), $scenario));
            }

            $this->newLine();
        }

        return self::SUCCESS;
    }
}

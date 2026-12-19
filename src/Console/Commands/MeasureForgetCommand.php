<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Heat\Services\Costs;

/**
 * Clears the measured costs, so projections fall back to estimates.
 */
class MeasureForgetCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'heat:measure:forget';

    #[\Override]
    protected $description = 'Discards the measured costs, so projections go back to documented estimates.';

    #[\Override]
    protected $aliases = ['heat/measure/forget'];

    public function handle(Costs $costs): int
    {
        $this->line(sprintf('Cleared %d measured cost(s).', $costs->clear()));

        return self::SUCCESS;
    }
}

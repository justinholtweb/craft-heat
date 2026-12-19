<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Heat\Console\Concerns\WritesReports;
use JustinHoltWeb\Heat\Services\Machine;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Shows what Heat can read about this machine, and what it had to guess.
 */
class CapacityMachineCommand extends Command
{
    use CraftCommand;
    use WritesReports;

    #[\Override]
    protected $signature = 'heat:capacity:machine';

    #[\Override]
    protected $description = 'Shows what Heat can read about this machine, and what it had to guess.';

    #[\Override]
    protected $aliases = ['heat/capacity/machine'];

    public function handle(Machine $machine): int
    {
        $resources = $machine->resources();

        $this->heading('This machine');

        foreach ($resources->notes as $note) {
            $this->line('  '.OutputFormatter::escape($note));
        }

        $guessed = $resources->guessedFields();

        if ($guessed !== []) {
            $this->newLine();
            $this->line('<fg=yellow>  Not read from the machine: '.implode(', ', $guessed).'</>');
        }

        $findings = $machine->findings();

        if ($findings !== []) {
            $this->heading('Configuration');

            foreach ($findings as $finding) {
                $colour = match ($finding['level']) {
                    'critical' => 'red',
                    'warning' => 'yellow',
                    default => 'gray',
                };

                // The level is printed as a word, so it survives NO_COLOR and a log file.
                $this->line(sprintf('  <fg=%s>%s</>  %s', $colour, strtoupper($finding['level']), OutputFormatter::escape($this->wrap($finding['message'], 10))));
            }
        }

        return self::SUCCESS;
    }
}

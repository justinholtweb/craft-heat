<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Concerns;

use JustinHoltWeb\Heat\Data\MeasurementRun;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Heat's console voice: headings, wrapped prose, and the table a measurement pass prints.
 *
 * Colour is decoration only. Every verdict, warning and skip is also a word or a symbol (`!`, `·`),
 * so nothing is lost on a monochrome terminal, in a log file, or to a screen reader — and Symfony
 * Console drops the colour entirely when `NO_COLOR` is set or the output is not a terminal.
 */
trait WritesReports
{
    protected function heading(string $text): void
    {
        $this->newLine();
        $this->line('<options=bold;fg=cyan>'.OutputFormatter::escape($text).'</>');
        $this->line('<fg=gray>'.str_repeat('─', min(78, max(20, mb_strlen($text)))).'</>');
    }

    /** Wraps prose to the terminal, indenting continuation lines so lists stay readable. */
    protected function wrap(string $text, int $indent): string
    {
        return str_replace("\n", "\n".str_repeat(' ', $indent), wordwrap($text, max(40, 96 - $indent)));
    }

    protected function bullet(string $marker, string $text, string $colour = 'gray', int $indent = 4): void
    {
        $this->line(sprintf('  <fg=%s>%s</> %s', $colour, $marker, OutputFormatter::escape($this->wrap($text, $indent))));
    }

    protected function ms(float $value): string
    {
        return $value >= 1000
            ? number_format($value / 1000, 2).'s'
            : number_format($value, $value < 10 ? 1 : 0).'ms';
    }

    protected function renderRun(MeasurementRun $run): void
    {
        $this->heading('Measured');

        $this->line(sprintf(
            '<fg=gray>  %-26s %9s %9s %9s %9s %8s %8s</>',
            'scenario', 'wall', 'cpu', 'database', 'blocked', 'queries', 'memory',
        ));

        foreach ($run->costs as $key => $cost) {
            $spread = $run->spreads[$key] ?? null;

            $this->line(sprintf(
                '  <fg=%s>%-26s %9s %9s %9s %9s %8s %8s</>%s',
                $cost->bypassesPhp ? 'green' : 'yellow',
                OutputFormatter::escape($cost->label),
                $this->ms($cost->wallMs),
                $cost->bypassesPhp ? '—' : $this->ms($cost->cpuMs()),
                $cost->bypassesPhp ? '—' : $this->ms($cost->dbMs),
                $cost->bypassesPhp ? '—' : $this->ms($cost->externalMs),
                $cost->bypassesPhp ? '—' : (string) $cost->queries,
                $cost->bypassesPhp ? '—' : number_format($cost->memoryMb, 0).'MB',
                $cost->bypassesPhp ? '  (served ahead of PHP)' : '',
            ));

            if ($spread !== null) {
                $this->line(sprintf(
                    '<fg=gray>  %-26s %9s %9s   %d samples, %d failed%s</>',
                    '  p50 / p95',
                    $this->ms($spread['p50']),
                    $this->ms($spread['p95']),
                    $spread['usable'],
                    $spread['failed'],
                    $spread['proxied'] > 0 ? sprintf(', %d served ahead of PHP', $spread['proxied']) : '',
                ));
            }
        }

        $this->newLine();
        $this->line(sprintf('<options=bold>  A bare Craft request costs %s before your templates do anything.</>', $this->ms($run->requestFloorMs)));
        $this->line(sprintf(
            '<fg=gray>  %d requests in %s, sent by %s.</>',
            $run->requests,
            number_format($run->durationSeconds, 1).'s',
            OutputFormatter::escape($run->client),
        ));

        if ($run->notes !== []) {
            $this->heading('What that means');

            foreach ($run->notes as $note) {
                $this->bullet('·', $note, 'yellow');
                $this->newLine();
            }
        }

        if ($run->skipped !== []) {
            $this->heading('Not measured');

            foreach ($run->skipped as $skip) {
                $this->bullet('·', $skip);
                $this->newLine();
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Console\Commands;

use CraftCms\Cms\Console\CraftCommand;
use Illuminate\Console\Command;
use JustinHoltWeb\Heat\Measure\PlanBuilder;
use JustinHoltWeb\Heat\Services\Measure;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

/**
 * Writes a measurement plan for `heat-load` to run from another machine.
 *
 * Another machine is the honest place for a load generator to be: whatever runs on the box being
 * measured competes with it, however lightly. So this exports everything `heat-load` needs — the
 * pages, the probe tokens, a throwaway account to sign in with — and `heat:measure:ingest` takes the
 * results back. The plan expires, and so does everything in it.
 */
class MeasurePlanCommand extends Command
{
    use CraftCommand;

    #[\Override]
    protected $signature = 'heat:measure:plan
        {--out=heat-plan.json : Where to write the plan}
        {--ttl=900 : Seconds the plan and its tokens stay valid, up to 3600}
        {--force : Overwrite the file if it exists}';

    #[\Override]
    protected $description = 'Writes a measurement plan for heat-load to run from another machine.';

    #[\Override]
    protected $aliases = ['heat/measure/plan'];

    public function handle(Measure $measure): int
    {
        $out = (string) $this->option('out');
        $ttl = (int) $this->option('ttl');

        if ($ttl < 60 || $ttl > PlanBuilder::MAX_TTL) {
            $this->error(sprintf('--ttl must be between 60 and %d seconds. A plan holds a password; an hour is plenty.', PlanBuilder::MAX_TTL));

            return self::INVALID;
        }

        if ($out === '' || is_dir($out)) {
            $this->error('--out must be a file path.');

            return self::INVALID;
        }

        if (file_exists($out) && ! $this->option('force')) {
            $this->error(sprintf('%s already exists. Pass --force to overwrite it.', $out));

            return self::INVALID;
        }

        try {
            ['plan' => $plan, 'warnings' => $warnings] = $measure->plan($ttl);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Created private before a byte of it is written: the plan holds two probe tokens and the
        // throwaway account's password, and a file that is world-readable for an instant has been
        // world-readable.
        $previous = umask(0077);

        try {
            if (file_exists($out)) {
                @chmod($out, 0600);
            }

            $written = @file_put_contents($out, $plan->toJson(JSON_PRETTY_PRINT)."\n");
            @chmod($out, 0600);
        } finally {
            umask($previous);
        }

        if ($written === false) {
            $plan->account?->destroy();
            $this->error(sprintf('Could not write %s.', $out));

            return self::FAILURE;
        }

        $this->info(sprintf('Wrote plan %s to %s.', $plan->id, OutputFormatter::escape($out)));
        $this->newLine();
        $this->line('Run it from another machine with heat-load:');
        $this->newLine();
        $this->line(sprintf('  heat-load run --plan %s --out results.jsonl', escapeshellarg(basename($out))));
        $this->newLine();
        $this->line('then bring the results back here, before the plan expires:');
        $this->newLine();
        $this->line('  php artisan heat:measure:ingest results.jsonl --save');
        $this->newLine();

        $this->warn(sprintf(
            '! The plan contains a short-lived credential: probe tokens and the password of a throwaway account. The account and the tokens expire at %s UTC. After that the account can’t sign in, and it is deleted shortly afterwards — by a queued job, or by garbage collection or the scheduled sweep if the queue isn’t running. Ingesting the results deletes it straight away. Keep the file private and delete it once the results are in.',
            $plan->expiresAt->format('Y-m-d H:i:s'),
        ));

        foreach ($warnings as $warning) {
            $this->line('<fg=gray>  · '.OutputFormatter::escape($warning).'</>');
        }

        return self::SUCCESS;
    }
}

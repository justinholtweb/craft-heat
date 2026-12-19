<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Jobs;

use CraftCms\Cms\Queue\Job;
use JustinHoltWeb\Heat\Services\Measure;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Runs a measurement pass in the background.
 *
 * Queued rather than run in the request that asked for it, for the obvious reason — a pass takes
 * tens of seconds and a control-panel request should not — and for a less obvious one: run by the
 * built-in PHP client from a worker on the web tier, the pass is measuring a site that is already one
 * worker down. That is worth knowing about rather than hiding, and it is the strongest argument for
 * installing `heat-load`, which the pass's notes make whenever it falls back.
 */
class MeasureJob extends Job
{
    /** A pass is bounded by its own time budget; this only catches the one that is not. */
    public int $timeout = 3900;

    /** A pass that failed would fail the same way straight away. */
    public int $tries = 1;

    /** Roughly how many steps a pass reports, for the progress bar. */
    private const int STEPS = 6;

    /**
     * @param  bool  $saveRun  Whether to store the resulting projection as a run once the costs are in.
     */
    public function __construct(
        public bool $saveRun = true,
        public ?int $creatorId = null,
    ) {
        parent::__construct();
    }

    public function handle(Measure $measure): void
    {
        $step = 0;
        $measure->markState('running', t('Measuring now. The projection updates when the pass finishes.', category: 'heat'));

        try {
            $run = $measure->run(function (string $scenario, string $message) use (&$step): void {
                $step++;
                $this->setProgress((int) round(min(0.95, $step / self::STEPS) * 100), $message);
            });

            $measure->record($run, $this->saveRun, $this->creatorId);
        } catch (Throwable $e) {
            $measure->markState('failed', t('The measurement pass failed: {message}', ['message' => $e->getMessage()], category: 'heat'));

            throw $e;
        }

        $measure->markState('finished', t('Measured. The projection below now uses this site’s own costs.', category: 'heat'));
    }

    protected function defaultDescription(): string
    {
        return t('Measuring what a request costs', category: 'heat');
    }
}

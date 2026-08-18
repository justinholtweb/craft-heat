<?php

namespace justinholtweb\heat\jobs;

use Craft;
use craft\queue\BaseJob;
use justinholtweb\heat\Plugin;

/**
 * Runs a measurement pass in the background.
 *
 * Queued rather than run in the request that asked for it, for the obvious reason — a pass takes
 * tens of seconds and a control-panel request should not — and for a less obvious one: with Craft's
 * default queue runner the job arrives as its own HTTP request, so the pass is measuring a site that
 * is already one worker down. That is worth knowing about rather than hiding, and it is another
 * argument for a real queue runner, which the machine report already makes.
 */
class MeasureJob extends BaseJob
{
    /** Whether to store the resulting projection as a run once the costs are in. */
    public bool $saveRun = true;

    /** Roughly how many steps a pass reports, for the progress bar. */
    private const STEPS = 6;

    public function execute($queue): void
    {
        $plugin = Plugin::getInstance();
        $step = 0;

        $run = $plugin->measure->run(function(string $scenario, string $message) use ($queue, &$step) {
            $step++;
            $this->setProgress($queue, min(0.95, $step / self::STEPS), $message);
        });

        $plugin->costs->store($run);

        if (!$this->saveRun) {
            return;
        }

        $projection = $plugin->capacity->project();

        $plugin->runs->record(
            $projection,
            Craft::t('heat', '{mix}, measured', ['mix' => $projection->workload->label]),
            $plugin->getSettings()->defaultMix,
            $plugin->machine->report(),
            $plugin->machine->findings(),
        );
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('heat', 'Measuring what a request costs');
    }
}

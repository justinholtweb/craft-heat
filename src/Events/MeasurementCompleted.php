<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Events;

use Illuminate\Foundation\Events\Dispatchable;
use JustinHoltWeb\Heat\Data\MeasurementRun;
use JustinHoltWeb\Heat\Data\Run;

/**
 * A measurement pass has finished and its costs are in use.
 *
 * Fired however the pass was started — the control panel, MCP, the console, or results ingested from
 * a remote `heat-load` — so a site can react to new numbers in one place: post them to a channel,
 * compare them against a budget, start a deploy gate. `Event::listen(MeasurementCompleted::class, …)`.
 */
final class MeasurementCompleted
{
    use Dispatchable;

    /**
     * @param  Run|null  $run  The projection kept as a run, when the pass was asked to keep one.
     * @param  int|null  $creatorId  The user who started it, when a user did.
     */
    public function __construct(
        public readonly MeasurementRun $measurement,
        public readonly ?Run $run = null,
        public readonly ?int $creatorId = null,
    ) {}
}

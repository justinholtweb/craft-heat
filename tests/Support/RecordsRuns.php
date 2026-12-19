<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Tests\Support;

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Data\Run;
use JustinHoltWeb\Heat\Plugin;
use JustinHoltWeb\Heat\Services\Runs;

trait RecordsRuns
{
    protected function pro(): void
    {
        Plugin::getInstance()->edition = Plugin::EDITION_PRO;
    }

    /** A stored run of a described machine, so the outcome is the test's rather than the host's. */
    protected function keepRun(string $label = 'Before the launch'): Run
    {
        $projection = new CapacityModel(heatResources(), Presets::workload(Presets::MIX_LAUNCH))->project([10, 100, 1000]);

        return app(Runs::class)->record($projection, $label, Presets::MIX_LAUNCH, ['php' => ['workerSource' => 'pm.max_children']], []);
    }
}

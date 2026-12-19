<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Plugin;
use JustinHoltWeb\Heat\Services\Runs;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Stored runs.
 *
 * A run's detail view rebuilds its projection from the machine and workload it was taken with,
 * rather than from today's. That is the entire reason runs are worth keeping: a projection replayed
 * against the current server would silently answer a different question from the one it was saved
 * to answer, and the difference between the two is precisely what somebody opening a three-month-old
 * run is trying to see.
 */
class RunsController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly Runs $runs,
        private readonly Plugin $plugin,
    ) {}

    public function index(): CpScreenResponse
    {
        return new CpScreenResponse()
            ->title(t('Runs', category: 'heat'))
            ->selectedSubnavItem('runs')
            ->crumbs([
                ['label' => t('Heat', category: 'heat'), 'url' => cp_url('heat')],
            ])
            ->contentTemplate('heat/runs/_index', [
                'runs' => $this->runs->all(),
                'canRun' => (bool) currentUser()?->can(Plugin::PERMISSION_RUN),
                'isPro' => $this->plugin->isPro(),
            ]);
    }

    public function show(int $runId): CpScreenResponse
    {
        $run = $this->runs->byId($runId) ?? abort(404, t('Run not found.', category: 'heat'));

        return new CpScreenResponse()
            ->title($run->label !== '' ? $run->label : t('Run #{id}', ['id' => $run->id], category: 'heat'))
            ->selectedSubnavItem('runs')
            ->crumbs([
                ['label' => t('Heat', category: 'heat'), 'url' => cp_url('heat')],
                ['label' => t('Runs', category: 'heat'), 'url' => cp_url('heat/runs')],
            ])
            ->contentTemplate('heat/runs/_detail', [
                'run' => $run,
                'projection' => $this->runs->replay($run),
                'mixes' => Presets::mixes(),
            ]);
    }

    public function destroy(int $runId): Response
    {
        if (! $this->runs->delete($runId)) {
            return $this->asFailure(t('Couldn’t delete that run.', category: 'heat'));
        }

        return $this->asSuccess(t('Run deleted.', category: 'heat'), redirect: cp_url('heat/runs'));
    }
}

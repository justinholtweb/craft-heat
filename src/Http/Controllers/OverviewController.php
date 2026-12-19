<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Jobs\MeasureJob;
use JustinHoltWeb\Heat\Plugin;
use JustinHoltWeb\Heat\Services\Capacity;
use JustinHoltWeb\Heat\Services\Costs;
use JustinHoltWeb\Heat\Services\Machine;
use JustinHoltWeb\Heat\Services\Measure;
use JustinHoltWeb\Heat\Services\Runs;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * The screen an admin lands on: what this machine can take, and what gives out first — and the
 * three things that can be done from it.
 */
class OverviewController
{
    use RespondsWithFlash;

    public function __construct(
        private readonly Capacity $capacity,
        private readonly Costs $costs,
        private readonly Machine $machine,
        private readonly Measure $measure,
        private readonly Plugin $plugin,
    ) {}

    public function index(Request $request): CpScreenResponse
    {
        $mix = $this->capacity->mix((string) $request->query('mix', ''));
        $user = currentUser();
        $canRun = (bool) $user?->can(Plugin::PERMISSION_RUN);

        $response = new CpScreenResponse()
            ->title(t('Heat', category: 'heat'))
            ->selectedSubnavItem('overview')
            ->contentTemplate('heat/overview/_content', [
                'projection' => $this->capacity->project($mix),
                'mix' => $mix,
                'mixes' => Presets::mixes(),
                'findings' => $this->machine->findings(),
                'canRun' => $canRun,
                'isAdmin' => (bool) $user?->isAdmin(),
                'isPro' => $this->plugin->isPro(),
                'measurement' => $this->costs->provenance(),
                'measuredElsewhere' => $this->costs->fromAnotherEnvironment(),
                'lastPass' => $this->measure->lastPass(),
                'passState' => $this->measure->state(),
            ]);

        if ($canRun) {
            $response->additionalButtonsTemplate('heat/overview/_buttons', ['mix' => $mix]);
        }

        return $response;
    }

    /**
     * Starts a measurement pass.
     *
     * Queued rather than run here: the pass takes tens of seconds, and a control-panel request that
     * sits open for tens of seconds is one a proxy will eventually cut off halfway through, leaving a
     * throwaway account behind and no result.
     */
    public function measure(Request $request): Response
    {
        try {
            $this->measure->guardEnvironment();
        } catch (RuntimeException $e) {
            return $this->asFailure($e->getMessage());
        }

        $message = t('Measuring. The projection updates when it finishes.', category: 'heat');
        $this->measure->markState('queued', t('Measurement queued. It starts when the queue runs it.', category: 'heat'));

        MeasureJob::dispatch(true, currentUser()?->getCraftUserId());

        return $this->asSuccess($message, redirect: self::returnUrl($request));
    }

    /**
     * Where a queued pass has got to, for the overview's live status region.
     */
    public function status(): JsonResponse
    {
        return response()->json($this->measure->state());
    }

    /**
     * Discards the measured costs, so projections fall back to estimates.
     */
    public function forget(Request $request): Response
    {
        $this->costs->clear();

        return $this->asSuccess(t('Measurements discarded.', category: 'heat'), redirect: self::returnUrl($request));
    }

    /**
     * Keeps the projection currently on screen, so it can be compared with a later one.
     */
    public function save(Request $request, Runs $runs): Response
    {
        $mix = $this->capacity->mix((string) $request->input('mix', ''));
        $projection = $this->capacity->project($mix);
        $label = trim((string) $request->input('label', ''));

        $run = $runs->record(
            $projection,
            $label !== '' ? mb_substr($label, 0, 255) : $projection->workload->label,
            $mix,
            $this->machine->report(),
            $this->machine->findings(),
        );

        return $this->asSuccess(t('Projection saved.', category: 'heat'), redirect: cp_url('heat/runs/'.$run->id));
    }

    /**
     * Where a form asked to come back to: only Heat's own control panel pages.
     */
    private static function returnUrl(Request $request): string
    {
        $path = (string) $request->input('return', 'heat');

        return cp_url(preg_match('#^heat(/[a-z0-9\-/]*)?(\?mix=[a-z]+)?$#', $path) === 1 ? $path : 'heat');
    }
}

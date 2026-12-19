<?php

namespace justinholtweb\heat\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\heat\jobs\MeasureJob;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\Plugin;
use yii\web\Response;

/**
 * The screen an admin lands on: what this machine can take, and what gives out first.
 */
class OverviewController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW);

        $plugin = Plugin::getInstance();
        $mix = $this->request->getQueryParam('mix') ?: $plugin->getSettings()->defaultMix;

        if (!array_key_exists($mix, Presets::mixes())) {
            $mix = Presets::MIX_BROWSING;
        }

        $projection = $plugin->capacity->project($mix);
        $passState = $plugin->measure->queuedPassState();

        return $this->renderTemplate('heat/overview/index', [
            'title' => Craft::t('heat', 'Heat'),
            'selectedSubnavItem' => 'overview',
            'projection' => $projection,
            'mix' => $mix,
            'mixes' => Presets::mixes(),
            'machine' => $plugin->machine->report(),
            'findings' => $plugin->machine->findings(),
            'canRun' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_RUN),
            'isPro' => $plugin->isPro(),
            'measurement' => $plugin->costs->provenance(),
            'measuredElsewhere' => $plugin->costs->fromAnotherEnvironment(),
            'passState' => $passState,
            'passMessage' => self::stateMessage($passState),
        ]);
    }

    /**
     * Where a queued pass has got to, for the overview's status line.
     *
     * Polled while a pass is queued or running, so the page can say when it has finished — in a
     * live region, which is the only way somebody using a screen reader finds out without
     * reloading the page to check.
     */
    public function actionStatus(): Response
    {
        $this->requireAcceptsJson();
        $this->requirePermission(Plugin::PERMISSION_VIEW);

        $state = Plugin::getInstance()->measure->queuedPassState();

        return $this->asJson([
            'state' => $state,
            'message' => self::stateMessage($state),
        ]);
    }

    /**
     * The words for a pass's state, shared by the first render and every poll after it.
     */
    public static function stateMessage(?string $state): string
    {
        return match ($state) {
            'queued' => Craft::t('heat', 'A measurement pass is queued. It starts when the queue runs.'),
            'running' => Craft::t('heat', 'A measurement pass is running.'),
            'failed' => Craft::t('heat', 'The last measurement pass failed. The queue manager has the error.'),
            default => '',
        };
    }

    /**
     * Starts a measurement pass.
     *
     * Queued rather than run here: the pass takes tens of seconds, and a control-panel request that
     * sits open for tens of seconds is one a proxy will eventually cut off halfway through, leaving
     * a throwaway account behind and no result.
     */
    public function actionMeasure(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_RUN);

        // Refused here as well as in the job, so the person who pressed the button is told why
        // instead of finding a failed job in the queue later.
        $refusal = Plugin::getInstance()->measure->productionRefusal();

        if ($refusal !== null) {
            $this->setFailFlash($refusal);

            return $this->redirectToPostedUrl();
        }

        Craft::$app->getQueue()->push(new MeasureJob());

        $this->setSuccessFlash(Craft::t('heat', 'Measuring. The projection updates when it finishes.'));

        return $this->redirectToPostedUrl();
    }

    /**
     * Discards the measured costs, so projections fall back to estimates.
     */
    public function actionForget(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_RUN);

        Plugin::getInstance()->costs->clear();

        $this->setSuccessFlash(Craft::t('heat', 'Measurements discarded.'));

        return $this->redirectToPostedUrl();
    }

    /**
     * Keeps the projection currently on screen, so it can be compared with a later one.
     */
    public function actionSave(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_RUN);

        $plugin = Plugin::getInstance();
        $mix = $this->request->getBodyParam('mix') ?: $plugin->getSettings()->defaultMix;

        if (!array_key_exists($mix, Presets::mixes())) {
            $mix = Presets::MIX_BROWSING;
        }

        $projection = $plugin->capacity->project($mix);

        $run = $plugin->runs->record(
            $projection,
            (string)($this->request->getBodyParam('label') ?: $projection->workload->label),
            $mix,
            $plugin->machine->report(),
            $plugin->machine->findings(),
        );

        $this->setSuccessFlash(Craft::t('heat', 'Projection saved.'));

        return $this->redirect('heat/runs/' . $run->id);
    }
}

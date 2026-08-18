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
        ]);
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

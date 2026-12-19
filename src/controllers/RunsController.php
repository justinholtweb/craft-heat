<?php

namespace justinholtweb\heat\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\Plugin;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Stored runs.
 *
 * A run's detail view rebuilds its projection from the machine and workload it was taken with,
 * rather than from today's. That is the entire reason runs are worth keeping: a projection replayed
 * against the current server would silently answer a different question from the one it was saved
 * to answer, and the difference between the two is precisely what somebody opening a three-month-old
 * run is trying to see.
 */
class RunsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW);

        return $this->renderTemplate('heat/runs/index', [
            'title' => Craft::t('heat', 'Runs'),
            'selectedSubnavItem' => 'runs',
            'runs' => Plugin::getInstance()->runs->all(),
            'mixes' => Presets::mixes(),
        ]);
    }

    public function actionDetail(int $runId): Response
    {
        $this->requirePermission(Plugin::PERMISSION_VIEW);

        $run = Plugin::getInstance()->runs->byId($runId);

        if ($run === null) {
            throw new NotFoundHttpException('Run not found.');
        }

        return $this->renderTemplate('heat/runs/detail', [
            'title' => $run->label !== '' ? $run->label : Craft::t('heat', 'Run #{id}', ['id' => $run->id]),
            'selectedSubnavItem' => 'runs',
            'run' => $run,
            'projection' => Plugin::getInstance()->runs->replay($run),
            'mixes' => Presets::mixes(),
        ]);
    }

    public function actionDelete(): Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_RUN);

        Plugin::getInstance()->runs->delete((int)$this->request->getRequiredBodyParam('runId'));

        $this->setSuccessFlash(Craft::t('heat', 'Run deleted.'));

        return $this->redirect('heat/runs');
    }
}

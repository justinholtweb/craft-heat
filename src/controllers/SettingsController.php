<?php

namespace justinholtweb\heat\controllers;

use Craft;
use craft\web\Controller;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\Plugin;
use yii\web\Response;

class SettingsController extends Controller
{
    public function actionIndex(): Response
    {
        $this->requireAdmin();

        $plugin = Plugin::getInstance();

        return $this->renderTemplate('heat/settings/index', [
            'title' => Craft::t('heat', 'Settings'),
            'selectedSubnavItem' => 'settings',
            'plugin' => $plugin,
            'settings' => $plugin->getSettings(),
            'mixes' => Presets::mixes(),
            'machine' => $plugin->machine->report(),
            'resources' => $plugin->machine->resources(),
        ]);
    }

    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requireAdmin();

        $plugin = Plugin::getInstance();

        /** @var Settings $settings */
        $settings = $plugin->getSettings();
        $settings->setAttributes($this->request->getBodyParam('settings', []), false);

        if (!Craft::$app->getPlugins()->savePluginSettings($plugin, $settings->getAttributes())) {
            $this->setFailFlash(Craft::t('heat', 'Couldn’t save settings.'));

            Craft::$app->getUrlManager()->setRouteParams(['settings' => $settings]);

            return null;
        }

        // The probes memoise, and the overrides that were just saved change what they resolve to.
        $plugin->machine->forget();

        $this->setSuccessFlash(Craft::t('heat', 'Settings saved.'));

        return $this->redirectToPostedUrl();
    }
}

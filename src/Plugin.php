<?php

namespace justinholtweb\heat;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\UrlHelper;
use craft\log\MonologTarget;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\services\Capacity;
use justinholtweb\heat\services\Costs;
use justinholtweb\heat\services\Machine;
use justinholtweb\heat\services\Measure;
use justinholtweb\heat\services\Runs;
use justinholtweb\heat\services\Targets;
use justinholtweb\heat\web\Instrumentation;
use yii\base\Event;

/**
 * Heat — find out how hot your site can run before it melts.
 *
 * Two halves that only mean something together. Heat *measures* what a request genuinely costs
 * this site on this machine, and then *models* what happens when there are ten thousand of them.
 * Either half alone is the thing everybody already has: a load tester that tells you the site fell
 * over at some number without saying why, or a spreadsheet full of assumptions that has never met
 * your templates.
 *
 * @property-read Machine $machine
 * @property-read Capacity $capacity
 * @property-read Measure $measure
 * @property-read Costs $costs
 * @property-read Targets $targets
 * @property-read Runs $runs
 * @property-read Settings $settings
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const EDITION_LITE = 'lite';
    public const EDITION_PRO = 'pro';

    /** See projections and past runs. */
    public const PERMISSION_VIEW = 'heat:view';

    /** Start a run — which puts real load on the site, so it is its own permission. */
    public const PERMISSION_RUN = 'heat:run';

    /** Change scenarios, workloads and the machine overrides everything is modelled against. */
    public const PERMISSION_MANAGE = 'heat:manage';

    /** Log category used by everything in the plugin. */
    public const LOG_CATEGORY = 'heat';

    public string $schemaVersion = '1.1.0';
    public bool $hasCpSection = true;
    public bool $hasCpSettings = true;

    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    public static function config(): array
    {
        return [
            'components' => [
                'machine' => Machine::class,
                'capacity' => Capacity::class,
                'measure' => Measure::class,
                'costs' => Costs::class,
                'targets' => Targets::class,
                'runs' => Runs::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        $this->registerLogging();
        $this->registerCpUrlRules();
        $this->registerPermissions();

        // As early as a plugin can act, which matters: everything expensive about a request is
        // still ahead of this point, and only what is ahead can be measured.
        Instrumentation::register();
    }

    /**
     * Whether the Pro feature set is available.
     *
     * Every edition check goes through here rather than calling `is()` directly, so the Lite/Pro
     * boundary is auditable in one place.
     */
    public function isPro(): bool
    {
        return $this->is(self::EDITION_PRO, '>=');
    }

    protected function createSettingsModel(): Settings
    {
        return new Settings();
    }

    public function getSettingsResponse(): mixed
    {
        return Craft::$app->getResponse()->redirect(UrlHelper::cpUrl('heat/settings'));
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $user = Craft::$app->getUser();

        $subnav = [
            'overview' => ['label' => Craft::t('heat', 'Overview'), 'url' => 'heat'],
            'runs' => ['label' => Craft::t('heat', 'Runs'), 'url' => 'heat/runs'],
        ];

        if ($user->getIsAdmin()) {
            $subnav['settings'] = ['label' => Craft::t('heat', 'Settings'), 'url' => 'heat/settings'];
        }

        $item['subnav'] = $subnav;

        return $item;
    }

    private function registerLogging(): void
    {
        /** @var Settings $settings */
        $settings = $this->getSettings();

        Craft::getLogger()->dispatcher->targets[] = new MonologTarget([
            'name' => self::LOG_CATEGORY,
            'categories' => [self::LOG_CATEGORY],
            'level' => $settings->logLevel,
            'logContext' => false,
            'allowLineBreaks' => true,
            'maxFiles' => 10,
        ]);
    }

    private function registerCpUrlRules(): void
    {
        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_CP_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['heat'] = 'heat/overview/index';
                $event->rules['heat/runs'] = 'heat/runs/index';
                $event->rules['heat/runs/<runId:\d+>'] = 'heat/runs/detail';
                $event->rules['heat/settings'] = 'heat/settings/index';
            }
        );
    }

    private function registerPermissions(): void
    {
        Event::on(
            UserPermissions::class,
            UserPermissions::EVENT_REGISTER_PERMISSIONS,
            function(RegisterUserPermissionsEvent $event) {
                $event->permissions[] = [
                    'heading' => Craft::t('heat', 'Heat'),
                    'permissions' => [
                        self::PERMISSION_VIEW => [
                            'label' => Craft::t('heat', 'View projections and runs'),
                        ],
                        self::PERMISSION_RUN => [
                            'label' => Craft::t('heat', 'Start a run'),
                            'info' => Craft::t('heat', 'A run puts real requests through the site.'),
                        ],
                        self::PERMISSION_MANAGE => [
                            'label' => Craft::t('heat', 'Manage scenarios and workloads'),
                        ],
                    ],
                ];
            }
        );
    }
}

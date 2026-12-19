<?php

namespace justinholtweb\heat;

use Craft;
use craft\base\Plugin as BasePlugin;
use craft\elements\User;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterGqlQueriesEvent;
use craft\events\RegisterGqlSchemaComponentsEvent;
use craft\events\RegisterGqlTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\log\MonologTarget;
use craft\services\Gc;
use craft\services\Gql;
use craft\services\UserPermissions;
use craft\web\UrlManager;
use justinholtweb\heat\gql\GqlAccess;
use justinholtweb\heat\gql\queries\HeatQueries;
use justinholtweb\heat\gql\types\HeatAdviceType;
use justinholtweb\heat\gql\types\HeatMixType;
use justinholtweb\heat\gql\types\HeatProjectionRowType;
use justinholtweb\heat\gql\types\HeatProjectionType;
use justinholtweb\heat\gql\types\HeatRunType;
use justinholtweb\heat\gql\types\HeatWallType;
use justinholtweb\heat\measure\TestUser;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\services\Capacity;
use justinholtweb\heat\services\Costs;
use justinholtweb\heat\services\Machine;
use justinholtweb\heat\services\Measure;
use justinholtweb\heat\services\Runs;
use justinholtweb\heat\services\Targets;
use justinholtweb\heat\web\Instrumentation;
use Throwable;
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

    /** The first Craft version whose MCP server Heat's tools are written for. */
    public const MCP_MIN_CRAFT_VERSION = '5.12.1';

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
        $this->registerGraphQl();
        $this->registerMcp();
        $this->registerProbeAccountExpiry();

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

    /**
     * Whether this Craft has the MCP server Heat's tools need (5.12.1 or later).
     */
    public static function mcpAvailable(?string $craftVersion = null): bool
    {
        return version_compare($craftVersion ?? Craft::$app->getVersion(), self::MCP_MIN_CRAFT_VERSION, '>=')
            && class_exists(\craft\services\Mcp::class)
            && class_exists(\Mcp\Capability\Attribute\McpTool::class);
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

        return $this->customiseNavItem($item, $this->getSettings());
    }

    /**
     * The sidebar label and icon from settings: pasted SVG (sanitised every time it is drawn), then
     * an icon name, then Heat's own icon. Craft's own Settings → Control Panel Navigation overrides
     * still win, because Craft applies them afterwards. A bad value never breaks the nav — the
     * sidebar is on every control panel page, and a typo in a plugin setting should not be able to
     * take it down.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function customiseNavItem(array $item, Settings $settings): array
    {
        $label = trim((string)$settings->navLabel);

        if ($label !== '') {
            $item['label'] = mb_substr($label, 0, 64);
        }

        $svg = trim((string)$settings->navIconSvg);
        $icon = trim((string)$settings->navIcon);

        try {
            if ($svg !== '' && Settings::isSvgMarkup($svg)) {
                $sanitised = Html::svg($svg, true, true, true);

                if ($sanitised !== '') {
                    $item['icon'] = $sanitised;

                    return $item;
                }
            }

            if ($icon !== '' && Settings::iconExists($icon)) {
                $item['icon'] = $icon;
            }
        } catch (Throwable $e) {
            Craft::warning(
                sprintf('Couldn’t draw the custom nav icon: %s', $e->getMessage()),
                self::LOG_CATEGORY,
            );
        }

        return $item;
    }

    /**
     * Holds every throwaway account to the expiry written into its username: no sign-in after it,
     * and deletion by garbage collection for any the delayed queue job missed — a site with no queue
     * runner, or a job that failed. Neither handler touches a user without the probe prefix.
     */
    private function registerProbeAccountExpiry(): void
    {
        Event::on(User::class, User::EVENT_BEFORE_AUTHENTICATE, [TestUser::class, 'guardSignIn']);

        Event::on(Gc::class, Gc::EVENT_RUN, function() {
            try {
                TestUser::sweep();
            } catch (Throwable $e) {
                Craft::warning('Heat could not sweep expired probe accounts: ' . $e->getMessage(), self::LOG_CATEGORY);
            }
        });
    }

    /**
     * MCP tools, on Craft 5.12.1 and later. Nothing here touches an MCP class on older Craft,
     * where the server doesn't exist, so the plugin still installs on 5.3+.
     */
    private function registerMcp(): void
    {
        if (!self::mcpAvailable()) {
            return;
        }

        Event::on(
            \craft\services\Mcp::class,
            \craft\services\Mcp::EVENT_REGISTER_CAPABILITY_TYPES,
            static function(RegisterComponentTypesEvent $event) {
                $event->types[] = mcp\HeatTools::class;
            },
        );
    }

    /**
     * Read-only GraphQL queries for projections, runs and mixes, behind the `heatProjections:read`
     * scope and never on the public schema.
     */
    private function registerGraphQl(): void
    {
        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_TYPES, function(RegisterGqlTypesEvent $event) {
            $event->types[] = HeatProjectionType::class;
            $event->types[] = HeatWallType::class;
            $event->types[] = HeatProjectionRowType::class;
            $event->types[] = HeatAdviceType::class;
            $event->types[] = HeatRunType::class;
            $event->types[] = HeatMixType::class;
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_QUERIES, function(RegisterGqlQueriesEvent $event) {
            $event->queries = array_merge($event->queries, HeatQueries::getQueries());
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_SCHEMA_COMPONENTS, function(RegisterGqlSchemaComponentsEvent $event) {
            $event->queries[Craft::t('heat', 'Heat')] = [
                GqlAccess::SCOPE . ':read' => [
                    'label' => Craft::t('heat', 'Query Heat projections and runs (heatCapacity, heatRuns, heatRun, heatMixes). Never available on the public schema.'),
                ],
            ];
        });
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

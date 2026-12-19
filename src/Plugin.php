<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat;

use CraftCms\Cms\Auth\Events\LoginUserRetrieved;
use CraftCms\Cms\Cp\Data\NavItem;
use CraftCms\Cms\Cp\Icons as CpIcons;
use CraftCms\Cms\Cp\IconSets;
use CraftCms\Cms\GarbageCollection\Events\RunningGarbageCollection;
use CraftCms\Cms\Gql\Events\GqlSchemaComponentsResolving;
use CraftCms\Cms\Mcp\CapabilityRegistry;
use CraftCms\Cms\Plugin\Plugin as BasePlugin;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\IconPicker;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Controls\Textarea;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Heading;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\User\Data\Permission;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel as FoundationKernel;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Heat\Console\Commands\CapacityCommand;
use JustinHoltWeb\Heat\Console\Commands\CapacityMachineCommand;
use JustinHoltWeb\Heat\Console\Commands\CapacityMixesCommand;
use JustinHoltWeb\Heat\Console\Commands\MeasureCommand;
use JustinHoltWeb\Heat\Console\Commands\MeasureForgetCommand;
use JustinHoltWeb\Heat\Console\Commands\MeasureIngestCommand;
use JustinHoltWeb\Heat\Console\Commands\MeasurePlanCommand;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Gql\GqlAccess;
use JustinHoltWeb\Heat\Gql\Queries\HeatQueries;
use JustinHoltWeb\Heat\Http\Middleware\MeasureRequest;
use JustinHoltWeb\Heat\Mcp\HeatTools;
use JustinHoltWeb\Heat\Measure\PlanBuilder;
use JustinHoltWeb\Heat\Measure\TestUser;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Services\Capacity;
use JustinHoltWeb\Heat\Services\Costs;
use JustinHoltWeb\Heat\Services\Machine;
use JustinHoltWeb\Heat\Services\Measure;
use JustinHoltWeb\Heat\Services\Runs;
use JustinHoltWeb\Heat\Services\Targets;
use Override;
use Throwable;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * Heat — find out how hot your site can run before it melts.
 *
 * Two halves that only mean something together. Heat *measures* what a request genuinely costs
 * this site on this machine, and then *models* what happens when there are ten thousand of them.
 * Either half alone is the thing everybody already has: a load tester that tells you the site fell
 * over at some number without saying why, or a spreadsheet full of assumptions that has never met
 * your templates.
 *
 * A native Craft 6 plugin: a Laravel service provider, with Heat's services as container
 * singletons, Eloquent over Heat 5's tables, Artisan commands, a queued job, a log channel and a
 * scheduled sweep. No Yii.
 *
 * @method Settings getSettings()
 */
class Plugin extends BasePlugin
{
    public const string EDITION_LITE = 'lite';

    public const string EDITION_PRO = 'pro';

    /** See projections and past runs. */
    public const string PERMISSION_VIEW = 'heat:view';

    /** Start a run — which puts real load on the site, so it is its own permission. */
    public const string PERMISSION_RUN = 'heat:run';

    /** Change scenarios, workloads and the machine overrides everything is modelled against. */
    public const string PERMISSION_MANAGE = 'heat:manage';

    /** The Laravel log channel Heat writes to (`storage/logs/heat-*.log` unless the site defines its own). */
    public const string LOG_CHANNEL = 'heat';

    /** Unchanged from 5.x: the tables are the same. */
    public string $schemaVersion = '1.1.0';

    /**
     * Sites upgrade from Heat 5, so `database/migrations/Install.php` can describe the final schema.
     */
    public string $minVersionRequired = '5.0.0';

    public bool $hasCpSection = true;

    public bool $hasCpSettings = true;

    protected array $styles = [
        __DIR__.'/../resources/css/heat.css' => 'css/heat.css',
    ];

    protected array $scripts = [
        __DIR__.'/../resources/js/heat.js' => 'js/heat.js',
    ];

    protected array $commands = [
        MeasureCommand::class,
        MeasurePlanCommand::class,
        MeasureIngestCommand::class,
        MeasureForgetCommand::class,
        CapacityCommand::class,
        CapacityMachineCommand::class,
        CapacityMixesCommand::class,
    ];

    protected array $gqlQueries = [
        HeatQueries::class,
    ];

    #[Override]
    public static function editions(): array
    {
        return [
            self::EDITION_LITE,
            self::EDITION_PRO,
        ];
    }

    #[Override]
    protected static function createSettings(): Settings
    {
        return new Settings;
    }

    public function register(): void
    {
        parent::register();

        // The plugin itself, so services can ask it which edition is running without a static call.
        $this->app->instance(self::class, $this);

        // One instance of each per request: the machine is probed once, and every service shares one
        // settings object.
        foreach ([
            Machine::class, Capacity::class, Costs::class, Runs::class, Targets::class, Measure::class,
            PlanBuilder::class,
        ] as $service) {
            $this->app->singleton($service);
        }
    }

    public function boot(CapabilityRegistry $capabilities): void
    {
        $this->app->bind(Settings::class, fn () => $this->getSettings());

        $this->registerLogChannel();
        $this->registerProbeAccountExpiry();

        // MCP: the tools are on Craft's own server (`php artisan craft:mcp:serve`, or HTTP).
        $capabilities->register(HeatTools::class);

        Event::listen(GqlSchemaComponentsResolving::class, function (GqlSchemaComponentsResolving $event): void {
            $event->queries[t('Heat', category: 'heat')] = [
                GqlAccess::SCOPE.':read' => ['label' => t('Query Heat projections and runs (heatCapacity, heatRuns, heatRun, heatMixes). Never available on the public schema.', category: 'heat')],
            ];
        });

        // As early as a plugin can act, which matters: everything expensive about a request is still
        // ahead of the first global middleware, and only what is ahead can be measured.
        if (! $this->app->runningInConsole()) {
            $kernel = $this->app->make(HttpKernel::class);

            // @phpstan-ignore instanceof.alwaysTrue (the contract has no prependMiddleware(); every real kernel does)
            if ($kernel instanceof FoundationKernel) {
                $kernel->prependMiddleware(MeasureRequest::class);
            }
        }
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
     * A `heat` log channel, unless the site defines its own in `config/logging.php` (to send Heat's
     * messages to Slack, Papertrail or a stack, say).
     */
    private function registerLogChannel(): void
    {
        if (config('logging.channels.'.self::LOG_CHANNEL) !== null) {
            return;
        }

        config(['logging.channels.'.self::LOG_CHANNEL => [
            'driver' => 'daily',
            'path' => storage_path('logs/heat.log'),
            'level' => $this->getSettings()->logLevel,
            'days' => 10,
            'replace_placeholders' => true,
        ]]);
    }

    /**
     * Holds every throwaway account to the expiry written into its username: no sign-in after it, and
     * deletion by garbage collection for any the delayed queued job missed — a site on the sync queue
     * or with no worker, or a job that failed. Neither listener touches a user without the probe
     * prefix.
     */
    private function registerProbeAccountExpiry(): void
    {
        Event::listen(LoginUserRetrieved::class, static function (LoginUserRetrieved $event): void {
            TestUser::guardSignIn($event);
        });

        Event::listen(RunningGarbageCollection::class, function (): void {
            try {
                app(Measure::class)->sweepOrphans();
            } catch (Throwable $e) {
                Log::channel(self::LOG_CHANNEL)->warning('Heat could not sweep expired probe accounts: '.$e->getMessage());
            }
        });
    }

    /**
     * An hourly sweep on Laravel's scheduler (`php artisan schedule:run` from cron, or
     * `schedule:work`): throwaway accounts that nothing can still be using — an exported plan whose
     * results never came back, a pass that was killed — are deleted once their embedded expiry has
     * passed, by the same rule garbage collection and the start of every pass use. It overlaps with
     * both deliberately: whichever runs first cleans up.
     */
    #[Override]
    protected function schedule(Schedule $schedule): void
    {
        $schedule->call(function (): void {
            try {
                app(Measure::class)->sweepOrphans();
            } catch (Throwable $e) {
                Log::channel(self::LOG_CHANNEL)->warning('Heat could not sweep leftover probe accounts: '.$e->getMessage());
            }
        })
            ->hourly()
            ->name('heat:probe-accounts:sweep')
            ->withoutOverlapping(30);
    }

    #[Override]
    protected function getPermissions(): array
    {
        return [
            new Permission(
                key: self::PERMISSION_VIEW,
                label: t('View projections and runs', category: 'heat'),
            ),
            new Permission(
                key: self::PERMISSION_RUN,
                label: t('Start a run', category: 'heat'),
                info: t('A run puts real requests through the site.', category: 'heat'),
            ),
            new Permission(
                key: self::PERMISSION_MANAGE,
                label: t('Manage scenarios and workloads', category: 'heat'),
            ),
        ];
    }

    #[Override]
    public function getCpNavItem(): NavItem|array|null
    {
        $item = parent::getCpNavItem();
        $user = currentUser();

        if (! $item instanceof NavItem || $user === null || ! $user->can(self::PERMISSION_VIEW)) {
            return null;
        }

        $subnav = [
            new NavItem()->label(t('Overview', category: 'heat'))->href('heat'),
            new NavItem()->label(t('Runs', category: 'heat'))->href('heat/runs'),
        ];

        if ($user->isAdmin()) {
            $subnav[] = new NavItem()->label(t('Settings', category: 'heat'))->href('settings/plugins/heat');
        }

        $item->subnav($subnav);

        return $this->customiseNavItem($item, $this->getSettings());
    }

    /**
     * The sidebar label and icon from settings: label, then pasted SVG (sanitised every time it's
     * drawn), then an icon name. Craft's own Settings → Control Panel Navigation overrides win,
     * because Craft applies them afterwards. A bad value never takes the nav down.
     */
    public function customiseNavItem(NavItem $item, Settings $settings): NavItem
    {
        $label = trim((string) $settings->navLabel);

        if ($label !== '') {
            $item->label($label);
        }

        $svg = trim((string) $settings->navIconSvg);
        $icon = trim((string) $settings->navIcon);

        try {
            if ($svg !== '' && Settings::isSvgMarkup($svg)) {
                $sanitised = Html::svg($svg, sanitize: true, namespace: true);

                if ($sanitised !== '') {
                    return $item->iconSvg($sanitised)->icon(null);
                }
            }

            if ($icon !== '' && IconSets::parse($icon) !== null) {
                // A custom set's icon (`set:name`) is drawn server-side.
                return $item->iconSvg(CpIcons::svg($icon))->icon(null);
            }

            if ($icon !== '' && Settings::iconExists($icon)) {
                return $item->icon($icon)->iconSvg(null);
            }
        } catch (Throwable $e) {
            Log::channel(self::LOG_CHANNEL)->warning('Heat couldn’t draw the custom nav icon: '.$e->getMessage());
        }

        return $item;
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): ?Ui
    {
        try {
            $resources = $this->app->make(Machine::class)->resources();
        } catch (Throwable) {
            $resources = null;
        }

        // What the probe found here, so an override is a decision made with the probed number in
        // view rather than instead of it.
        $probed = function (string $field, string $unit = '') use ($resources): string {
            if ($resources === null) {
                return '';
            }

            $value = $resources->toArray()[$field] ?? null;

            return ' '.t('Probed here: {value}{unit} ({source}).', [
                'value' => is_float($value) ? rtrim(rtrim(number_format($value, 2, '.', ''), '0'), '.') : (string) $value,
                'unit' => $unit,
                'source' => $resources->sourceOf($field),
            ], category: 'heat');
        };

        $mixes = [];

        foreach (Presets::mixes() as $handle => $label) {
            $mixes[] = ['label' => t($label, category: 'heat'), 'value' => $handle];
        }

        return Ui::make([
            Heading::make('heat-model', t('The model', category: 'heat')),
            Field::make(t('Default traffic mix', category: 'heat'), Choice::make('defaultMix')->options($mixes))
                ->instructions(t('Which mix the overview opens on.', category: 'heat')),
            Field::make(t('Think time (seconds)', category: 'heat'), Number::make('thinkTimeSeconds')->min(0)->max(3600)->step(0.1))
                ->instructions(t('Seconds a visitor spends on a page before clicking the next one. Leave at 0 to use each mix’s own figure. This single number is the difference between “ten thousand visitors” and “ten thousand requests a second”, so it is worth arguing about: ten seconds is ordinary browsing, three is someone hunting for something, thirty is someone reading.', category: 'heat')),

            Heading::make('heat-machine', t('The machine to model', category: 'heat'))
                ->description(t('Heat probes whatever it is running on, which is very often a laptop. Set anything you know about production here and it will be used instead — a stated number is treated as fact rather than inference. Leave a field at 0 to keep probing for it.', category: 'heat')),
            Field::make(t('PHP workers', category: 'heat'), Number::make('phpWorkers')->min(0)->max(100000))
                ->instructions(t('`pm.max_children`, or `MaxRequestWorkers`.', category: 'heat').$probed('phpWorkers')),
            Field::make(t('CPU cores', category: 'heat'), Number::make('cpuCores')->min(0)->max(4096)->step(0.1))
                ->instructions(t('Cores available to the web tier.', category: 'heat').$probed('cpuCores')),
            Field::make(t('Memory available to the worker pool (MB)', category: 'heat'), Number::make('availableMemoryMb')->min(0)->step(1))
                ->instructions(t('What is left after the OS, the database and everything else on the box.', category: 'heat').$probed('availableMemoryMb', ' MB')),
            Field::make(t('Database connection limit', category: 'heat'), Number::make('dbMaxConnections')->min(0)->max(100000))
                ->instructions(t('`max_connections`.', category: 'heat').$probed('dbMaxConnections')),
            Field::make(t('Query parallelism', category: 'heat'), Number::make('dbCores')->min(0)->max(4096)->step(0.1))
                ->instructions(t('How many queries the database can genuinely run at once — its core count, not its connection limit.', category: 'heat').$probed('dbCores')),
            Field::make(t('Request timeout (seconds)', category: 'heat'), Number::make('requestTimeoutSeconds')->min(0)->max(3600)->step(0.1))
                ->instructions(t('When the web server gives up and returns a 504.', category: 'heat').$probed('requestTimeoutSeconds', ' s')),

            Heading::make('heat-limits', t('Limits on measurement runs', category: 'heat'))
                ->description(t('A measurement pass sends real requests through the real site. These are the ceilings on how hard it is ever allowed to push, and they are capped in code as well as here — a typo in a text field should not be able to turn a diagnostic into an outage.', category: 'heat')),
            Field::make(t('Allow runs on production', category: 'heat'), Lightswitch::make('allowProduction'))
                ->instructions(t('Off by default. The environment best placed to give a useful answer is also the one that would suffer most from being asked. Staging first.', category: 'heat')),
            Field::make(t('Samples per scenario', category: 'heat'), Number::make('samplesPerScenario')->min(1)->max(500))
                ->instructions(t('Measured requests per scenario, per pass. More samples narrow the answer and lengthen the run.', category: 'heat')),
            Field::make(t('Warm-up requests', category: 'heat'), Number::make('warmupRequests')->min(0)->max(100))
                ->instructions(t('Requests made and discarded first. The first visitor to a page pays for OPcache compiling the templates and the database filling its buffer pool; measuring that would describe a state the site is only ever in once.', category: 'heat')),
            Field::make(t('Verify TLS certificates', category: 'heat'), Lightswitch::make('verifyTls'))
                ->instructions(t('Leave on. Local development with a self-signed certificate is the only good reason to turn it off.', category: 'heat')),
            Field::make(t('Maximum requests per run', category: 'heat'), Number::make('maxRequests')->min(1)->max(20000)),
            Field::make(t('Time budget per run (seconds)', category: 'heat'), Number::make('maxRunSeconds')->min(1)->max(3600)),
            Field::make(t('Abort at this error rate', category: 'heat'), Number::make('abortErrorRate')->min(0)->max(1)->step(0.01))
                ->instructions(t('From 0 to 1. A run that keeps going once the site starts erroring is no longer measuring the site — it is measuring the error page, while making things worse.', category: 'heat')),

            Heading::make('heat-client', t('Load generator', category: 'heat'))
                ->description(t('Which HTTP client sends the measurement pass’s requests. heat-load is a separate binary: it does not occupy one of the PHP workers it is counting, and it can run from another machine.', category: 'heat')),
            Field::make(t('Client', category: 'heat'), Choice::make('loadGenerator')->options([
                ['label' => t('heat-load when it can run here, otherwise the built-in client', category: 'heat'), 'value' => Settings::LOAD_GENERATOR_AUTO],
                ['label' => t('Always heat-load (a pass fails if it cannot run)', category: 'heat'), 'value' => Settings::LOAD_GENERATOR_BINARY],
                ['label' => t('Always the built-in PHP client', category: 'heat'), 'value' => Settings::LOAD_GENERATOR_PHP],
            ])),
            Field::make(t('heat-load path', category: 'heat'), Text::make('loadGeneratorPath')->placeholder('$HEAT_LOAD_BINARY'))
                ->instructions(t('Optional. A path or an environment variable. Leave empty to look for `$HEAT_LOAD_BINARY`, then `vendor/bin/heat-load`, then `heat-load` on the PATH.', category: 'heat')),

            Heading::make('heat-nav', t('Control panel', category: 'heat'))
                ->description(t('How Heat appears in the control panel’s sidebar. An override set in Settings → Control Panel Navigation takes precedence.', category: 'heat')),
            Field::make(t('Sidebar label', category: 'heat'), Text::make('navLabel')->placeholder('Heat'))
                ->instructions(t('Leave empty for “Heat”.', category: 'heat')),
            Field::make(t('Sidebar icon', category: 'heat'), IconPicker::make('navIcon'))
                ->instructions(t('Leave empty for Heat’s own icon.', category: 'heat')),
            Field::make(t('Custom SVG icon', category: 'heat'), Textarea::make('navIconSvg')->rows(4)->monospace())
                ->instructions(t('Optional. Paste one `<svg>` element to use instead of the icon above. It’s sanitised every time it’s drawn; a single-colour icon using `currentColor` matches the rest of the sidebar.', category: 'heat')),

            Heading::make('heat-housekeeping', t('Housekeeping', category: 'heat')),
            Field::make(t('Runs to keep', category: 'heat'), Number::make('keepRuns')->min(1)->max(1000))
                ->instructions(t('Pro keeps this many runs, newest first. Lite keeps the most recent one.', category: 'heat')),
            Field::make(t('Log level', category: 'heat'), Choice::make('logLevel')->options(array_map(
                fn (string $level) => ['label' => ucfirst($level), 'value' => $level],
                ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'],
            )))
                ->instructions(t('For the `heat` log channel (`storage/logs/heat-*.log`), unless `config/logging.php` defines its own.', category: 'heat')),
        ]);
    }
}

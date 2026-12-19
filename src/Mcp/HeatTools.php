<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Mcp;

use CraftCms\Cms\Mcp\Attributes\RequiresPermission;
use CraftCms\Cms\Mcp\McpActor;
use CraftCms\Cms\User\Contracts\CraftUser;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\Run;
use JustinHoltWeb\Heat\Jobs\MeasureJob;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Plugin;
use JustinHoltWeb\Heat\Services\Capacity;
use JustinHoltWeb\Heat\Services\Costs;
use JustinHoltWeb\Heat\Services\Machine;
use JustinHoltWeb\Heat\Services\Measure;
use JustinHoltWeb\Heat\Services\Runs;
use JustinHoltWeb\Heat\Support\Presenter;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use RuntimeException;

use function CraftCms\Cms\cp_url;

/**
 * Heat's tools for Craft's MCP server (registered in Plugin::boot()).
 *
 * Every tool acts as the MCP actor and makes the permission checks the control panel makes. Heat's
 * services are constructor-injected: they are container singletons in Craft 6, so the tool gets the
 * configured instances rather than fresh ones.
 *
 * All but one only read. `heat_measure` starts a measurement pass, and even that only queues it —
 * a pass takes tens of seconds and sends real requests, which is not something to run inside a tool
 * call that a client may time out and retry.
 *
 * Tool names, arguments and output shapes are final — public approvals are stored by name — and
 * identical to Heat 5's. The shapes come from {@see Presenter}.
 */
class HeatTools
{
    /** For the optional mix argument: `null` must be in the enum too, or an explicit null is rejected. */
    private const array MIX_FILTER = [
        Presets::MIX_BROWSING,
        Presets::MIX_LAUNCH,
        Presets::MIX_MEMBERS,
        Presets::MIX_EDITORIAL,
        null,
    ];

    /** The most simultaneous visitors a projection will be asked about. */
    private const int MAX_VISITORS = 10_000_000;

    public function __construct(
        private readonly McpActor $actor,
        private readonly Capacity $capacity,
        private readonly Costs $costs,
        private readonly Machine $machine,
        private readonly Runs $runs,
        private readonly Measure $measure,
        private readonly Settings $settings,
        private readonly Plugin $plugin,
    ) {}

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'heat_status',
        description: 'How much traffic this Craft site can take, for the default traffic mix: the ceiling in requests per second and which resource sets it, how many simultaneous visitors it serves comfortably and at how many it falls over, every resource that runs out in the order it runs out, and whether the per-request costs were measured on this site or are estimates. Visitors are people, each pausing between pages, not requests.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function status(): array
    {
        $this->user(Plugin::PERMISSION_VIEW);
        $mix = $this->capacity->mix();
        $provenance = $this->costs->provenance();

        return Presenter::status(
            $this->capacity->projectFor($mix),
            $mix,
            $this->plugin->isPro() ? Plugin::EDITION_PRO : Plugin::EDITION_LITE,
            $provenance['measuredAt'],
            $provenance['client'],
            $this->capacity->contextWarnings(),
            cp_url('heat'),
        );
    }

    /**
     * @param  array<mixed>|null  $users  Validated here as well as by the schema.
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'heat_project',
        description: 'Projects how this site behaves as simultaneous visitors grow, for a traffic mix and optionally a different machine — for example “what if we had 64 PHP workers and 16 cores”. Returns the ceiling, the resources in the order they run out, a row per visitor count (requests per second, how busy the limiting resource is from 0 to 1, typical and slowest-5% response time in milliseconds, requests in flight, and a verdict of ok, queueing or failing), what to do about each limit, and the assumptions behind it. Nothing is saved.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function project(
        #[Schema(enum: self::MIX_FILTER, description: 'Traffic mix, from heat_mixes_list. Defaults to the site’s default mix.')]
        ?string $mix = null,
        #[Schema(items: ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_VISITORS], description: 'Simultaneous visitor counts to project, instead of the default ladder.')]
        ?array $users = null,
        #[Schema(minimum: 0, maximum: 3600, description: 'Seconds a visitor pauses between pages. Defaults to the mix’s own figure.')]
        ?float $thinkTimeSeconds = null,
        #[Schema(minimum: 1, maximum: 100000, description: 'PHP workers to model instead of the ones Heat found.')]
        ?int $workers = null,
        #[Schema(minimum: 0.1, maximum: 4096, description: 'CPU cores to model.')]
        ?float $cores = null,
        #[Schema(minimum: 1, description: 'Megabytes of RAM the PHP worker pool may use.')]
        ?float $memoryMb = null,
        #[Schema(minimum: 1, maximum: 100000, description: 'Database connection limit to model.')]
        ?int $connections = null,
    ): array {
        $this->user(Plugin::PERMISSION_VIEW);

        if ($mix !== null && ! array_key_exists($mix, Presets::mixes())) {
            throw new ToolCallException(sprintf('Unknown mix: %s. heat_mixes_list has the ones that exist.', $mix));
        }

        $ladder = null;

        if ($users !== null && $users !== []) {
            $ladder = [];

            foreach ($users as $count) {
                if (! is_int($count) || $count < 1 || $count > self::MAX_VISITORS) {
                    throw new ToolCallException(sprintf('Visitor counts must be whole numbers from 1 to %d.', self::MAX_VISITORS));
                }

                $ladder[] = $count;
            }
        }

        if ($thinkTimeSeconds !== null && ($thinkTimeSeconds < 0 || $thinkTimeSeconds > 3600)) {
            throw new ToolCallException('thinkTimeSeconds must be between 0 and 3600.');
        }

        $overrides = array_filter([
            'phpWorkers' => $workers,
            'cpuCores' => $cores,
            'availableMemoryMb' => $memoryMb,
            'dbMaxConnections' => $connections,
        ], static fn ($value): bool => $value !== null && $value > 0);

        $mix = $this->capacity->mix($mix);

        return Presenter::project(
            $this->capacity->projectFor($mix, $ladder, $thinkTimeSeconds, $overrides),
            $mix,
            $this->costs->provenance()['measuredAt'],
            $this->capacity->contextWarnings(),
        );
    }

    /**
     * @return array{mixes: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'heat_mixes_list',
        description: 'Lists the traffic mixes Heat can project — what the visitors are doing, such as normal browsing or launch day with a cold cache — with a handle to pass to heat_project.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function listMixes(): array
    {
        $this->user(Plugin::PERMISSION_VIEW);

        return ['mixes' => Presenter::mixes()];
    }

    /**
     * @return array{values: list<array<string, mixed>>, craft: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'heat_machine',
        description: 'What Heat knows about the server it models: PHP workers, CPU cores, memory, database connections and the rest, each with how it was found (read from the machine, inferred, a default guess, or an override set in Heat’s settings), plus the Craft settings that change capacity and any concern each one raises.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function machine(): array
    {
        $this->user(Plugin::PERMISSION_VIEW);

        return Presenter::machine(
            $this->machine->resources(),
            $this->machine->report(),
            $this->machine->findings(),
            array_keys($this->settings->machineOverrides()),
        );
    }

    /**
     * @return array{total: int, runs: list<array<string, mixed>>}
     */
    #[McpTool(
        name: 'heat_runs_list',
        description: 'Lists kept projections (runs), newest first, with each one’s ceiling, the resource that set it, comfortable and breaking visitor counts, and whether its costs were measured or estimated.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function listRuns(
        #[Schema(minimum: 1, maximum: 100)]
        int $limit = 20,
        #[Schema(minimum: 0)]
        int $offset = 0,
    ): array {
        $this->user(Plugin::PERMISSION_VIEW);

        return [
            'total' => $this->runs->total(),
            'runs' => array_map(
                fn (Run $run) => $this->summary($run),
                $this->runs->all(max(1, min(100, $limit)), max(0, $offset)),
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'heat_run_get',
        description: 'One kept projection in full, replayed against the machine and costs it was taken with rather than today’s: the machine, the assumptions, the visitor ladder, the resources in the order they run out, the advice and the warnings. Omit runId for the latest.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_VIEW)]
    public function getRun(
        #[Schema(minimum: 1, description: 'The run’s ID, from heat_runs_list. Defaults to the latest.')]
        ?int $runId = null,
    ): array {
        $this->user(Plugin::PERMISSION_VIEW);

        $run = $runId !== null ? $this->runs->byId($runId) : $this->runs->latest();

        if ($run === null) {
            throw new ToolCallException('Run not found.');
        }

        $projection = $this->runs->replay($run);

        $machine = Presenter::machine(
            Resources::fromArray((array) ($run->projection['resources'] ?? [])),
            $run->machine,
            $run->findings,
        );

        if ($projection === null) {
            return [
                'run' => $this->summary($run),
                'machine' => $machine,
                'assumptions' => null,
                'rows' => [],
                'walls' => [],
                'advice' => [],
                'warnings' => ['This run’s stored detail could not be read, so only its headline numbers survive.'],
            ];
        }

        $presented = Presenter::projection($projection, $run->mix, $run->measuredAt);

        return [
            'run' => $this->summary($run),
            'machine' => $machine,
            'assumptions' => Presenter::assumptions($projection),
            'rows' => $presented['rows'],
            'walls' => $presented['walls'],
            'advice' => $presented['advice'],
            'warnings' => $presented['warnings'],
        ];
    }

    /**
     * @return array{queued: bool, message: string}
     */
    #[McpTool(
        name: 'heat_measure',
        description: 'Starts a measurement pass: Heat requests this site’s own pages one at a time, a few dozen in all, to find what a request really costs here, then uses those costs in every projection. It goes on Craft’s queue and runs when the queue does; it isn’t run here. It creates and deletes a throwaway account. Refused on production unless Heat’s settings allow it.',
    )]
    #[RequiresPermission('accessCp')]
    #[RequiresPermission(Plugin::PERMISSION_RUN)]
    public function measure(): array
    {
        $user = $this->user(Plugin::PERMISSION_RUN);

        try {
            $this->measure->guardEnvironment();
        } catch (RuntimeException $e) {
            throw new ToolCallException($e->getMessage());
        }

        $this->measure->markState('queued', 'Measurement queued. It starts when the queue runs it.');
        MeasureJob::dispatch(true, $user->getCraftUserId());

        return [
            'queued' => true,
            'message' => 'The measurement pass is on the queue. Once the queue has run it, heat_status reports measured costs and when they were taken.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Run $run): array
    {
        return Presenter::run($run, cp_url('heat/runs/'.$run->id));
    }

    /**
     * The actor, if they hold `$permission`. Craft's server already hides the tool from anyone
     * without it; this keeps the handler safe when it's called some other way.
     */
    private function user(string $permission): CraftUser
    {
        $user = $this->actor->user();

        if (! $user->can('accessCp') || ! $user->can($permission)) {
            throw new ToolCallException('You don’t have permission to do that.');
        }

        return $user;
    }
}

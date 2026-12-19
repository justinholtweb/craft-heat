<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Services;

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Capacity\Projection;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\ScenarioCost;
use JustinHoltWeb\Heat\Data\Workload;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Plugin;
use JustinHoltWeb\Heat\Support\Presenter;

/**
 * The seam between "what this site is" and "what the arithmetic says".
 *
 * Everything below this line is pure — {@see CapacityModel} has never heard of Craft and cannot be
 * made to care about it — and everything above it is configuration. Keeping the join in one small
 * service is what lets the model be tested against described machines rather than real ones, and
 * what lets the same measurements be re-projected against a different traffic mix without touching
 * the site at all.
 */
class Capacity
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Costs $costs,
        private readonly Machine $machine,
        private readonly Plugin $plugin,
    ) {}

    /**
     * Builds the workload to project: a preset mix, with measured costs swapped in where they
     * exist and the configured think time applied.
     *
     * @param  array<string, ScenarioCost>|null  $measured  Null uses whatever the last pass measured.
     */
    public function workload(?string $mix = null, ?array $measured = null): Workload
    {
        // Measured costs replace the estimates automatically and silently — there is no switch to
        // forget to flip. A pass that has run is a pass whose numbers are in use.
        $measured ??= $this->costs->all();

        $workload = Presets::workload($this->mix($mix), $measured);

        if ($this->settings->thinkTimeSeconds > 0) {
            $workload = $workload->withThinkTime($this->settings->thinkTimeSeconds);
        }

        if (! $this->plugin->isPro()) {
            $workload = $workload->withoutActors([
                ScenarioCost::ACTOR_EDITOR,
                ScenarioCost::ACTOR_QUEUE,
            ]);
        }

        return $workload;
    }

    public function model(?Workload $workload = null, ?Resources $resources = null): CapacityModel
    {
        return new CapacityModel(
            $resources ?? $this->machine->resources(),
            $workload ?? $this->workload(),
        );
    }

    /**
     * @param  list<int>|null  $ladder
     */
    public function project(?string $mix = null, ?array $ladder = null): Projection
    {
        return $this->model($this->workload($mix))->project($ladder);
    }

    /**
     * A projection for a mix, optionally for a different machine or a different pause between
     * pages — the "what if we had 64 workers" question. Never saved.
     *
     * @param  list<int>|null  $ladder
     * @param  array<string, int|float>  $overrides  Resource fields to model instead of the probed ones.
     */
    public function projectFor(?string $mix = null, ?array $ladder = null, ?float $thinkTimeSeconds = null, array $overrides = []): Projection
    {
        $workload = $this->workload($this->mix($mix));

        if ($thinkTimeSeconds !== null && $thinkTimeSeconds >= 0) {
            $workload = $workload->withThinkTime($thinkTimeSeconds);
        }

        $resources = $this->machine->resources();

        if ($overrides !== []) {
            $resources = $resources->withOverrides($overrides);
        }

        return new CapacityModel($resources, $workload)->project($ladder);
    }

    /**
     * The warnings the overview shows above a projection, for the surfaces that have no overview.
     *
     * @return list<string>
     */
    public function contextWarnings(): array
    {
        return Presenter::contextWarnings($this->plugin->isPro(), $this->costs->fromAnotherEnvironment());
    }

    /**
     * A known mix handle: the one asked for, else the default, else normal browsing.
     */
    public function mix(?string $mix = null): string
    {
        $mix = $mix !== null && $mix !== '' ? $mix : $this->settings->defaultMix;

        return array_key_exists($mix, Presets::mixes()) ? $mix : Presets::MIX_BROWSING;
    }
}

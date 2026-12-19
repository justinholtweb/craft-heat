<?php

namespace justinholtweb\heat\services;

use craft\base\Component;
use justinholtweb\heat\capacity\CapacityModel;
use justinholtweb\heat\capacity\Projection;
use justinholtweb\heat\helpers\Presenter;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\models\ScenarioCost;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\models\Workload;
use justinholtweb\heat\Plugin;

/**
 * The seam between "what this site is" and "what the arithmetic says".
 *
 * Everything below this line is pure — {@see CapacityModel} has never heard of Craft and cannot be
 * made to care about it — and everything above it is configuration. Keeping the join in one small
 * service is what lets the model be tested against described machines rather than real ones, and
 * what lets the same measurements be re-projected against a different traffic mix without touching
 * the site at all.
 */
class Capacity extends Component
{
    /**
     * Builds the workload to project: a preset mix, with measured costs swapped in where they
     * exist and the configured think time applied.
     *
     * @param array<string, ScenarioCost>|null $measured Null uses whatever the last pass measured.
     */
    public function workload(?string $mix = null, ?array $measured = null): Workload
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        // Measured costs replace the estimates automatically and silently — there is no switch to
        // forget to flip. A pass that has run is a pass whose numbers are in use.
        $measured ??= Plugin::getInstance()->costs->all();

        $workload = Presets::workload($mix ?? $settings->defaultMix, $measured);

        if ($settings->thinkTimeSeconds > 0) {
            $workload = $workload->withThinkTime($settings->thinkTimeSeconds);
        }

        if (!Plugin::getInstance()->isPro()) {
            $workload = $workload->withoutActors([
                ScenarioCost::ACTOR_EDITOR,
                ScenarioCost::ACTOR_QUEUE,
            ]);
        }

        return $workload;
    }

    public function model(?Workload $workload = null): CapacityModel
    {
        return new CapacityModel(
            Plugin::getInstance()->machine->resources(),
            $workload ?? $this->workload(),
        );
    }

    /**
     * @param list<int>|null $ladder
     */
    public function project(?string $mix = null, ?array $ladder = null): Projection
    {
        return $this->model($this->workload($mix))->project($ladder);
    }

    /**
     * Projects with explicit inputs: a mix, a ladder, a think time and machine overrides.
     *
     * The one route the console, the MCP tools and GraphQL all take, so a question asked three ways
     * gets one answer. An unknown mix falls back to the default rather than failing, because a
     * projection for the wrong mix is visibly labelled as such and an error teaches nothing.
     *
     * @param list<int>|null $ladder Visitor counts; null uses the default ladder.
     * @param array<string, int|float> $overrides Resource fields, as {@see \justinholtweb\heat\models\Resources::withOverrides()} takes them.
     */
    public function projectFor(?string $mix = null, ?array $ladder = null, ?float $thinkTimeSeconds = null, array $overrides = []): Projection
    {
        $workload = $this->workload($this->mixOrDefault($mix));

        if ($thinkTimeSeconds !== null && $thinkTimeSeconds >= 0) {
            $workload = $workload->withThinkTime($thinkTimeSeconds);
        }

        $resources = Plugin::getInstance()->machine->resources();

        if ($overrides !== []) {
            $resources = $resources->withOverrides($overrides);
        }

        return (new CapacityModel($resources, $workload))->project($ladder);
    }

    /**
     * The mix handle to use: the one asked for if it exists, otherwise the configured default.
     */
    public function mixOrDefault(?string $mix): string
    {
        if ($mix !== null && array_key_exists($mix, Presets::mixes())) {
            return $mix;
        }

        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        return array_key_exists($settings->defaultMix, Presets::mixes()) ? $settings->defaultMix : Presets::MIX_BROWSING;
    }

    /**
     * The warnings the overview shows above a projection, for the surfaces that have no overview.
     *
     * @return list<string>
     */
    public function contextWarnings(): array
    {
        $plugin = Plugin::getInstance();

        return Presenter::contextWarnings($plugin->isPro(), $plugin->costs->fromAnotherEnvironment());
    }
}

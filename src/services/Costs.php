<?php

namespace justinholtweb\heat\services;

use Craft;
use craft\base\Component;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use justinholtweb\heat\models\MeasurementRun;
use justinholtweb\heat\models\ScenarioCost;
use justinholtweb\heat\records\CostRecord;
use Throwable;

/**
 * The measured costs, kept so every later projection uses them.
 *
 * One row per scenario, overwritten by each pass — a history of costs is not what anybody wants,
 * because a cost only means something alongside the machine and the code it was measured on, and
 * that pairing is what a *run* records. This table answers a narrower question: what should the next
 * projection use instead of an estimate?
 *
 * The environment travels with each row for a reason that bites in practice. Measurements taken on a
 * laptop and a projection configured for production are each individually reasonable and together
 * meaningless, and the only way anybody notices is if the tool says so.
 */
class Costs extends Component
{
    /**
     * Records everything a pass measured.
     */
    public function store(MeasurementRun $run): void
    {
        $environment = (string)(Craft::$app->env ?: 'unknown');

        foreach ($run->costs as $key => $cost) {
            $record = CostRecord::findOne(['scenario' => $key]) ?? new CostRecord(['scenario' => $key]);
            $record->environment = $environment;
            // The client rides along in the payload rather than in a column of its own: it is a
            // fact about the pass, not about the scenario, and the table is shared unchanged with
            // Heat 6 so an upgrade carries the costs across.
            $record->payload = Json::encode($cost->toArray() + ['client' => $run->client]);
            $record->spread = Json::encode($run->spreads[$key] ?? []);
            $record->save(false);
        }
    }

    /**
     * Every measured cost, keyed by scenario, ready to be dropped into a workload.
     *
     * @return array<string, ScenarioCost>
     */
    public function all(): array
    {
        $costs = [];

        /** @var list<CostRecord> $records */
        $records = CostRecord::find()->all();

        foreach ($records as $record) {
            try {
                $data = $record->payload !== null ? (array)Json::decode($record->payload) : [];
            } catch (Throwable) {
                continue;
            }

            if ($data === []) {
                continue;
            }

            $costs[(string)$record->scenario] = ScenarioCost::fromArray($data);
        }

        return $costs;
    }

    /**
     * When and where the stored costs were measured.
     *
     * `client` is whoever sent the newest pass's requests — `heat-load 1.0.0` or `php` — or null
     * for costs stored before Heat recorded it.
     *
     * @return array{measuredAt: \DateTimeInterface|null, environments: list<string>, scenarios: int, client: string|null}
     */
    public function provenance(): array
    {
        /** @var list<CostRecord> $records */
        $records = CostRecord::find()->all();

        $latest = null;
        $client = null;
        $environments = [];

        foreach ($records as $record) {
            $when = DateTimeHelper::toDateTime($record->dateUpdated) ?: null;

            if ($when !== null && ($latest === null || $when > $latest)) {
                $latest = $when;
                $client = $this->clientOf($record);
            }

            $environments[] = (string)$record->environment;
        }

        return [
            'measuredAt' => $latest,
            'environments' => array_values(array_unique($environments)),
            'scenarios' => count($records),
            'client' => $client,
        ];
    }

    /**
     * Whether the stored costs came from somewhere other than here.
     */
    public function fromAnotherEnvironment(): bool
    {
        $environments = $this->provenance()['environments'];

        if ($environments === []) {
            return false;
        }

        return $environments !== [(string)(Craft::$app->env ?: 'unknown')];
    }

    public function clear(): int
    {
        return CostRecord::deleteAll();
    }

    private function clientOf(CostRecord $record): ?string
    {
        try {
            $data = $record->payload !== null ? (array)Json::decode($record->payload) : [];
        } catch (Throwable) {
            return null;
        }

        return isset($data['client']) && is_string($data['client']) && $data['client'] !== '' ? $data['client'] : null;
    }
}

<?php

namespace justinholtweb\heat\services;

use Craft;
use craft\base\Component;
use craft\helpers\DateTimeHelper;
use craft\helpers\Json;
use justinholtweb\heat\capacity\Projection;
use justinholtweb\heat\models\Run;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\Plugin;
use justinholtweb\heat\records\RunRecord;
use Throwable;

/**
 * Storing, listing and pruning runs.
 *
 * The pruning is not housekeeping. A run's payload is a complete snapshot of the machine, the
 * workload and the projection, which is a few tens of kilobytes of JSON; a scheduled projection
 * running nightly would put tens of megabytes into the database in a year for information nobody
 * will read. Keeping a bounded window is the difference between a history and a leak.
 */
class Runs extends Component
{
    /**
     * Saves a projection as a run and prunes anything past the keep limit.
     */
    public function save(Run $run): Run
    {
        $record = new RunRecord();
        $record->label = $run->label;
        $record->mix = $run->mix;
        $record->environment = $run->environment;
        $record->measured = $run->measured;
        $record->maxThroughput = $run->maxThroughput;
        $record->comfortableUsers = $run->comfortableUsers;
        $record->breakingUsers = $run->breakingUsers;
        $record->bottleneck = $run->bottleneck;
        $record->payload = Json::encode($run->payload());
        $record->save(false);

        $this->prune();

        return $this->toModel($record);
    }

    /**
     * Records a projection, including the machine it was taken from.
     *
     * @param array<string, mixed> $machine
     * @param list<array{level: string, message: string}> $findings
     */
    public function record(Projection $projection, string $label, string $mix, array $machine = [], array $findings = []): Run
    {
        return $this->save(Run::fromProjection(
            projection: $projection,
            label: $label,
            mix: $mix,
            environment: Craft::$app->env ?: 'unknown',
            machine: $machine,
            findings: $findings,
        ));
    }

    /**
     * @return list<Run>
     */
    public function all(int $limit = 50): array
    {
        $records = RunRecord::find()
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($limit)
            ->all();

        return array_map(fn(RunRecord $record): Run => $this->toModel($record), $records);
    }

    public function latest(): ?Run
    {
        return $this->all(1)[0] ?? null;
    }

    public function byId(int $id): ?Run
    {
        $record = RunRecord::findOne(['id' => $id]);

        return $record === null ? null : $this->toModel($record);
    }

    public function delete(int $id): bool
    {
        return RunRecord::deleteAll(['id' => $id]) > 0;
    }

    /**
     * How many runs are kept.
     *
     * Lite keeps the most recent one — enough to look at what you just asked for. Comparing two
     * runs is the Pro feature, because comparison is the thing worth paying for: a single capacity
     * number is a fact about today, and a pair of them is a fact about a change.
     */
    public function retentionLimit(): int
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        return Plugin::getInstance()->isPro() ? $settings->keepRuns : 1;
    }

    /**
     * Keeps the newest runs and drops the rest.
     */
    public function prune(): int
    {
        $survivors = RunRecord::find()
            ->select(['id'])
            ->orderBy(['dateCreated' => SORT_DESC, 'id' => SORT_DESC])
            ->limit($this->retentionLimit())
            ->column();

        if ($survivors === []) {
            return 0;
        }

        return RunRecord::deleteAll(['not', ['id' => $survivors]]);
    }

    private function toModel(RunRecord $record): Run
    {
        $payload = [];

        try {
            $payload = $record->payload !== null ? (array)Json::decode($record->payload) : [];
        } catch (Throwable) {
            // A payload that will not decode costs the detail view, not the list. An unreadable run
            // should still show its headline numbers, which live in real columns for exactly this
            // reason.
        }

        return new Run(
            id: (int)$record->id,
            label: (string)$record->label,
            mix: (string)$record->mix,
            environment: (string)$record->environment,
            measured: (bool)$record->measured,
            maxThroughput: $record->maxThroughput !== null ? (float)$record->maxThroughput : null,
            comfortableUsers: $record->comfortableUsers !== null ? (int)$record->comfortableUsers : null,
            breakingUsers: $record->breakingUsers !== null ? (int)$record->breakingUsers : null,
            bottleneck: (string)$record->bottleneck,
            projection: (array)($payload['projection'] ?? []),
            machine: (array)($payload['machine'] ?? []),
            findings: array_values((array)($payload['findings'] ?? [])),
            dateCreated: DateTimeHelper::toDateTime($record->dateCreated) ?: null,
        );
    }
}

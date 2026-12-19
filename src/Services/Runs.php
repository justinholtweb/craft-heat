<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Services;

use JustinHoltWeb\Heat\Capacity\CapacityModel;
use JustinHoltWeb\Heat\Capacity\Projection;
use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\Run;
use JustinHoltWeb\Heat\Data\Workload;
use JustinHoltWeb\Heat\Models\RunRecord;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Plugin;
use Throwable;

/**
 * Storing, listing, replaying and pruning runs.
 *
 * The pruning is not housekeeping. A run's payload is a complete snapshot of the machine, the
 * workload and the projection, which is a few tens of kilobytes of JSON; a scheduled projection
 * running nightly would put tens of megabytes into the database in a year for information nobody
 * will read. Keeping a bounded window is the difference between a history and a leak.
 */
class Runs
{
    public function __construct(
        private readonly Settings $settings,
        private readonly Plugin $plugin,
        private readonly Costs $costs,
    ) {}

    /**
     * Saves a projection as a run and prunes anything past the keep limit.
     */
    public function save(Run $run): Run
    {
        $record = new RunRecord;
        $record->label = $run->label;
        $record->mix = $run->mix;
        $record->environment = $run->environment;
        $record->measured = $run->measured;
        $record->maxThroughput = $run->maxThroughput;
        $record->comfortableUsers = $run->comfortableUsers;
        $record->breakingUsers = $run->breakingUsers;
        $record->bottleneck = $run->bottleneck;
        $record->payload = (string) json_encode($run->payload());
        $record->save();

        $this->prune();

        return $this->toModel($record);
    }

    /**
     * Records a projection, including the machine it was taken from.
     *
     * @param  array<string, mixed>  $machine
     * @param  list<array{level: string, message: string}>  $findings
     */
    public function record(Projection $projection, string $label, string $mix, array $machine = [], array $findings = []): Run
    {
        // Which client measured the costs, and when, travel with the run: a projection built on a
        // pass taken by the PHP client from a busy web tier and one taken by heat-load from another
        // machine are both honest, and not quite the same thing.
        $provenance = $this->costs->provenance();
        $measured = $provenance['scenarios'] > 0;

        return $this->save(Run::fromProjection(
            projection: $projection,
            label: $label,
            mix: $mix,
            environment: Costs::environment(),
            machine: $machine,
            findings: $findings,
            client: $measured ? $provenance['client'] : null,
            measuredAt: $measured ? $provenance['measuredAt'] : null,
        ));
    }

    /**
     * @return list<Run>
     */
    public function all(int $limit = 50, int $offset = 0): array
    {
        return RunRecord::query()
            ->newestFirst()
            ->offset(max(0, $offset))
            ->limit(max(1, $limit))
            ->get()
            ->map(fn (RunRecord $record): Run => $this->toModel($record))
            ->values()
            ->all();
    }

    public function total(): int
    {
        return RunRecord::query()->count();
    }

    public function latest(): ?Run
    {
        return $this->all(1)[0] ?? null;
    }

    public function byId(int $id): ?Run
    {
        $record = RunRecord::query()->find($id);

        return $record instanceof RunRecord ? $this->toModel($record) : null;
    }

    public function delete(int $id): bool
    {
        return RunRecord::query()->whereKey($id)->delete() > 0;
    }

    /**
     * Rebuilds a stored projection from the inputs it was made with.
     *
     * Built directly rather than through the Capacity service: the service probes today's machine,
     * which is the one thing a replay must not do. A projection replayed against the current server
     * would silently answer a different question from the one it was saved to answer.
     */
    public function replay(Run $run): ?Projection
    {
        $stored = $run->projection;

        if (! isset($stored['resources'], $stored['workload'])) {
            return null;
        }

        try {
            $model = new CapacityModel(
                Resources::fromArray((array) $stored['resources']),
                Workload::fromArray((array) $stored['workload']),
            );

            $ladder = array_map(
                static fn (array $row): int => (int) $row['users'],
                array_values((array) ($stored['rows'] ?? [])),
            );

            return $model->project($ladder === [] ? null : $ladder);
        } catch (Throwable) {
            // A payload from a version that stored something this one cannot rebuild costs the
            // detail, not the run: its headline numbers are real columns.
            return null;
        }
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
        return $this->plugin->isPro() ? $this->settings->keepRuns : 1;
    }

    /**
     * Keeps the newest runs and drops the rest.
     */
    public function prune(): int
    {
        $survivors = RunRecord::query()
            ->newestFirst()
            ->limit($this->retentionLimit())
            ->pluck('id')
            ->all();

        if ($survivors === []) {
            return 0;
        }

        return RunRecord::query()->whereNotIn('id', $survivors)->delete();
    }

    private function toModel(RunRecord $record): Run
    {
        $payload = [];

        try {
            $decoded = $record->payload !== null ? json_decode($record->payload, true) : [];
            $payload = is_array($decoded) ? $decoded : [];
        } catch (Throwable) {
            // A payload that will not decode costs the detail view, not the list. An unreadable run
            // should still show its headline numbers, which live in real columns for exactly this
            // reason.
        }

        $measurement = (array) ($payload['measurement'] ?? []);
        $measuredAt = null;

        if (is_string($measurement['measuredAt'] ?? null)) {
            try {
                $measuredAt = new \DateTimeImmutable($measurement['measuredAt']);
            } catch (Throwable) {
            }
        }

        return new Run(
            id: $record->id,
            label: $record->label,
            mix: $record->mix,
            environment: $record->environment,
            measured: $record->measured,
            maxThroughput: $record->maxThroughput,
            comfortableUsers: $record->comfortableUsers,
            breakingUsers: $record->breakingUsers,
            bottleneck: $record->bottleneck,
            projection: (array) ($payload['projection'] ?? []),
            machine: (array) ($payload['machine'] ?? []),
            findings: array_values((array) ($payload['findings'] ?? [])),
            dateCreated: $record->dateCreated,
            client: is_string($measurement['client'] ?? null) ? $measurement['client'] : null,
            measuredAt: $measuredAt,
        );
    }
}

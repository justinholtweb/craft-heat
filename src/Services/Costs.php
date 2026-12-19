<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Services;

use Carbon\CarbonInterface;
use JustinHoltWeb\Heat\Data\MeasurementRun;
use JustinHoltWeb\Heat\Data\ScenarioCost;
use JustinHoltWeb\Heat\Models\CostRecord;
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
 * meaningless, and the only way anybody notices is if the tool says so. The client that took the
 * measurement travels with it too, inside the payload, for the same reason.
 */
class Costs
{
    /**
     * Records everything a pass measured.
     */
    public function store(MeasurementRun $run): void
    {
        $environment = self::environment();

        foreach ($run->costs as $key => $cost) {
            $record = CostRecord::query()->where('scenario', $key)->first() ?? new CostRecord(['scenario' => $key]);
            $record->environment = $environment;
            $record->payload = (string) json_encode($cost->toArray() + ['client' => $run->client]);
            $record->spread = (string) json_encode($run->spreads[$key] ?? []);
            $record->save();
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

        try {
            $records = CostRecord::query()->get();
        } catch (Throwable) {
            // Mid-install, before the table exists: nothing measured yet.
            return [];
        }

        foreach ($records as $record) {
            $data = self::decode($record->payload);

            if ($data === []) {
                continue;
            }

            $costs[$record->scenario] = ScenarioCost::fromArray($data);
        }

        return $costs;
    }

    /**
     * When, where and with what the stored costs were measured.
     *
     * @return array{measuredAt: CarbonInterface|null, environments: list<string>, scenarios: int, client: string|null}
     */
    public function provenance(): array
    {
        try {
            $records = CostRecord::query()->get();
        } catch (Throwable) {
            return ['measuredAt' => null, 'environments' => [], 'scenarios' => 0, 'client' => null];
        }

        $latest = null;
        $client = null;
        $environments = [];

        foreach ($records as $record) {
            $when = $record->dateUpdated;

            if ($latest === null || $when > $latest) {
                $latest = $when;
                $client = self::decode($record->payload)['client'] ?? null;
            }

            $environments[] = $record->environment;
        }

        return [
            'measuredAt' => $latest,
            'environments' => array_values(array_unique($environments)),
            'scenarios' => $records->count(),
            'client' => is_string($client) && $client !== '' ? $client : null,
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

        return $environments !== [self::environment()];
    }

    public function clear(): int
    {
        try {
            return CostRecord::query()->delete();
        } catch (Throwable) {
            return 0;
        }
    }

    /** Laravel's environment name (`APP_ENV`), which Craft 6 uses as its own. */
    public static function environment(): string
    {
        $environment = (string) app()->environment();

        return $environment !== '' ? $environment : 'unknown';
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(?string $payload): array
    {
        if ($payload === null || $payload === '') {
            return [];
        }

        $data = json_decode($payload, true);

        return is_array($data) ? $data : [];
    }
}

<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\Workload;

/**
 * The finished answer: the ladder, the walls, and everything Heat had to assume to get there.
 *
 * The assumptions and warnings are part of the result rather than a footnote on it. A capacity
 * number carries an authority it has not earned unless it arrives attached to the guesses
 * underneath it — and the guesses are knowable, so there is no excuse for hiding them. A
 * projection built on an inferred worker count and estimated page costs should read as what it is:
 * a shape, not a promise.
 */
final class Projection
{
    /**
     * @param  list<ProjectionRow>  $rows
     * @param  list<ServiceCenter>  $centers
     * @param  list<Bottleneck>  $bottlenecks  Ranked, first to give out first.
     * @param  float  $maxThroughput  Requests per second the machine can complete, at best.
     * @param  float  $baselineSeconds  Response time with the server otherwise idle.
     * @param  int  $comfortableUsers  Most simultaneous people served without queueing.
     * @param  int|null  $breakingUsers  Fewest simultaneous people at which the site falls over, if the
     *                                   ladder reaches that far.
     * @param  list<string>  $assumptions  Every judgement call the numbers rest on.
     * @param  list<string>  $warnings  Reasons to trust the numbers less.
     */
    public function __construct(
        public readonly Resources $resources,
        public readonly Workload $workload,
        public readonly array $rows,
        public readonly array $centers,
        public readonly array $bottlenecks,
        public readonly float $maxThroughput,
        public readonly float $baselineSeconds,
        public readonly int $comfortableUsers,
        public readonly ?int $breakingUsers,
        public readonly array $assumptions = [],
        public readonly array $warnings = [],
    ) {}

    /**
     * The ceiling, or null when there isn't one.
     *
     * Templates get this rather than the raw property: INF is a perfectly good float in PHP and a
     * trap everywhere else, since Twig will happily format it, compare it and print "INF" into a
     * report. Null is the value a template already knows how to handle.
     */
    public function ceiling(): ?float
    {
        return is_finite($this->maxThroughput) ? $this->maxThroughput : null;
    }

    public function bottleneck(): ?Bottleneck
    {
        return $this->bottlenecks[0] ?? null;
    }

    public function secondBottleneck(): ?Bottleneck
    {
        return $this->bottlenecks[1] ?? null;
    }

    public function rowFor(int $users): ?ProjectionRow
    {
        foreach ($this->rows as $row) {
            if ($row->users === $users) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Whether every cost feeding this projection was measured rather than assumed.
     *
     * Drives how loudly the report hedges, and nothing else — an estimated projection is still
     * worth reading, it is just worth reading differently.
     */
    public function isMeasured(): bool
    {
        return $this->workload->isFullyMeasured();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'resources' => $this->resources->toArray(),
            'workload' => $this->workload->toArray(),
            'rows' => array_map(static fn (ProjectionRow $row): array => $row->toArray(), $this->rows),
            'centers' => array_map(static fn (ServiceCenter $center): array => [
                'key' => $center->key,
                'label' => $center->label,
                'servers' => $center->servers,
                'demandSeconds' => $center->demandSeconds,
                'ceiling' => is_finite($center->ceiling()) ? $center->ceiling() : null,
                'capacityNote' => $center->capacityNote,
                'estimated' => $center->estimated,
            ], $this->centers),
            'bottlenecks' => array_map(static fn (Bottleneck $b): array => [
                'key' => $b->key(),
                'rank' => $b->rank,
                'label' => $b->label(),
                'title' => $b->title,
                'summary' => $b->summary,
                'steps' => $b->steps,
                'ceiling' => is_finite($b->ceiling()) ? $b->ceiling() : null,
            ], $this->bottlenecks),
            'maxThroughput' => is_finite($this->maxThroughput) ? $this->maxThroughput : null,
            'baselineSeconds' => $this->baselineSeconds,
            'comfortableUsers' => $this->comfortableUsers,
            'breakingUsers' => $this->breakingUsers,
            'assumptions' => $this->assumptions,
            'warnings' => $this->warnings,
            'measured' => $this->isMeasured(),
        ];
    }
}

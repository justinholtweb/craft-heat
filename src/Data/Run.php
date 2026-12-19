<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Data;

use DateTimeInterface;
use JustinHoltWeb\Heat\Capacity\Projection;

/**
 * A projection as it was, kept.
 *
 * Runs are worth storing for one reason: capacity questions are almost never asked once. The
 * interesting form is "what changed" — the release that added forty queries to the homepage, the
 * cache that stopped being warmed, the host that quietly halved the CPU quota — and none of that is
 * visible in a single number, however accurate. A run therefore carries the machine and the
 * assumptions alongside the answer, so two of them can be compared without anybody having to
 * remember what the site looked like in March.
 */
final class Run
{
    /**
     * @param  array<string, mixed>  $projection  The full projection, as stored.
     * @param  array<string, mixed>  $machine  The probe report at the time.
     * @param  list<array{level: string, message: string}>  $findings
     * @param  string|null  $client  Who sent the measured costs' requests, if they were measured.
     * @param  DateTimeInterface|null  $measuredAt  When those costs were measured.
     */
    public function __construct(
        public readonly ?int $id,
        public readonly string $label,
        public readonly string $mix,
        public readonly string $environment,
        public readonly bool $measured,
        public readonly ?float $maxThroughput,
        public readonly ?int $comfortableUsers,
        public readonly ?int $breakingUsers,
        public readonly string $bottleneck,
        public readonly array $projection = [],
        public readonly array $machine = [],
        public readonly array $findings = [],
        public readonly ?DateTimeInterface $dateCreated = null,
        public readonly ?string $client = null,
        public readonly ?DateTimeInterface $measuredAt = null,
    ) {}

    /**
     * @param  array<string, mixed>  $machine
     * @param  list<array{level: string, message: string}>  $findings
     */
    public static function fromProjection(
        Projection $projection,
        string $label,
        string $mix,
        string $environment,
        array $machine = [],
        array $findings = [],
        ?string $client = null,
        ?DateTimeInterface $measuredAt = null,
    ): self {
        $bottleneck = $projection->bottleneck();

        return new self(
            id: null,
            label: $label,
            mix: $mix,
            environment: $environment,
            measured: $projection->isMeasured(),
            maxThroughput: is_finite($projection->maxThroughput) ? $projection->maxThroughput : null,
            comfortableUsers: $projection->comfortableUsers,
            breakingUsers: $projection->breakingUsers,
            bottleneck: $bottleneck?->key() ?? '',
            projection: $projection->toArray(),
            machine: $machine,
            findings: $findings,
            client: $client,
            measuredAt: $measuredAt,
        );
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'projection' => $this->projection,
            'machine' => $this->machine,
            'findings' => $this->findings,
            'measurement' => [
                'client' => $this->client,
                'measuredAt' => $this->measuredAt?->format(DateTimeInterface::ATOM),
            ],
        ];
    }
}

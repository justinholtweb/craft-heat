<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

/**
 * A resource that gives out, in the order it gives out.
 *
 * Heat reports the ranked list rather than only the winner, because the second entry is what makes
 * the first one actionable. "You are worker-bound at 57 requests per second" invites someone to
 * double the pool; "and the database gives out at 61" tells them not to bother. The order is the
 * advice.
 */
final class Bottleneck
{
    /**
     * @param  int  $rank  1 for the resource that gives out first.
     * @param  list<string>  $steps  What to do about it.
     */
    public function __construct(
        public readonly ServiceCenter $center,
        public readonly int $rank,
        public readonly string $title,
        public readonly string $summary,
        public readonly array $steps = [],
    ) {}

    public function key(): string
    {
        return $this->center->key;
    }

    public function label(): string
    {
        return $this->center->label;
    }

    /** Requests per second this resource alone permits. */
    public function ceiling(): float
    {
        return $this->center->ceiling();
    }

    /** The ceiling, or null when this resource imposes none. See {@see Projection::ceiling()}. */
    public function ceilingOrNull(): ?float
    {
        return is_finite($this->ceiling()) ? $this->ceiling() : null;
    }

    public function isBinding(): bool
    {
        return $this->rank === 1;
    }

    /**
     * How much room there is between this resource and the one before it.
     *
     * A second bottleneck 3% behind the first means fixing the first buys almost nothing, and that
     * is worth saying out loud before anyone spends a weekend on it.
     */
    public function headroomOver(Bottleneck $previous): float
    {
        $before = $previous->ceiling();

        if ($before <= 0.0 || ! is_finite($before)) {
            return 0.0;
        }

        return ($this->ceiling() - $before) / $before;
    }
}

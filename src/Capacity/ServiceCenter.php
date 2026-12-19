<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

/**
 * One finite resource a request has to get through, expressed the only two ways that matter:
 * how many of it there are, and how much of it a single request consumes.
 *
 * A PHP-FPM pool is 12 workers, and a request holds one for 210ms. A four-core box is 4 cores, and
 * a request burns 90ms of one. MySQL's connection limit is 151, and a Craft request holds one for
 * the whole 210ms. Different things physically, identical arithmetic — which is the entire reason
 * Heat can say *which* of them you run out of first, rather than just that you got slow.
 *
 * The ceiling is Little's law with the queue removed: if a request occupies one server for D
 * seconds and there are m servers, the system cannot complete more than m/D requests per second no
 * matter how it is tuned. That number is a bound, not an estimate — it holds regardless of arrival
 * pattern, scheduling or how the load is shaped. Everything else Heat reports is a model; this is
 * arithmetic.
 */
final class ServiceCenter
{
    /**
     * @param  string  $key  Stable identifier used to look up remediation text.
     * @param  string  $label  Human name for the report.
     * @param  string  $phrase  The same thing in the middle of a sentence. Separate because lowercasing
     *                          a label is the usual shortcut and it turns "CPU" into "cpu" — acronyms and articles are
     *                          not something a string function can work out.
     * @param  float  $servers  How many of this resource exist (m). Fractional for cgroup CPU quotas.
     * @param  float  $demandSeconds  How long one request occupies one of them (D).
     * @param  string  $capacityNote  How the server count was arrived at, verbatim, for the report.
     * @param  bool  $estimated  Whether the server count was inferred rather than read.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly float $servers,
        public readonly float $demandSeconds,
        public readonly string $phrase = '',
        public readonly string $capacityNote = '',
        public readonly bool $estimated = false,
    ) {}

    /** The label as it should appear mid-sentence. */
    public function phrase(): string
    {
        return $this->phrase !== '' ? $this->phrase : $this->label;
    }

    /**
     * Maximum requests per second this resource alone permits.
     *
     * A resource a request never touches — no database queries, no PHP at all — imposes no
     * ceiling, and returns INF rather than dividing by zero.
     */
    public function ceiling(): float
    {
        if ($this->demandSeconds <= 0.0 || $this->servers <= 0.0) {
            return $this->servers <= 0.0 ? 0.0 : INF;
        }

        return $this->servers / $this->demandSeconds;
    }

    /**
     * Fraction of this resource consumed at a given throughput. 1.0 means saturated.
     */
    public function utilizationAt(float $throughput): float
    {
        $ceiling = $this->ceiling();

        if ($ceiling === INF) {
            return 0.0;
        }

        if ($ceiling <= 0.0) {
            return 1.0;
        }

        return $throughput / $ceiling;
    }

    /**
     * Offered load in erlangs at a given throughput — the mean number of servers busy.
     */
    public function offeredLoadAt(float $throughput): float
    {
        return $throughput * $this->demandSeconds;
    }

    /**
     * Erlang-C wants a whole number of servers; a cgroup CPU quota of 2.5 cores does not.
     *
     * Rounding alone would move the ceiling — 2.5 cores rounded to 3 would quietly hand the site
     * 20% more capacity than it has — so the demand is rescaled by the same factor. The pair
     * {@see queueServers()} and {@see queueDemand()} therefore describe a whole-server queue with
     * *exactly* the ceiling of the fractional one, and the approximation is confined to the shape
     * of the waiting, which is where a model belongs, rather than to the size of the ceiling,
     * which is arithmetic and should not be approximated at all.
     */
    public function queueServers(): int
    {
        return max(1, (int) round($this->servers));
    }

    /** Per-request demand rescaled so that queueServers() / queueDemand() equals ceiling(). */
    public function queueDemand(): float
    {
        if ($this->servers <= 0.0) {
            return $this->demandSeconds;
        }

        return $this->demandSeconds * ($this->queueServers() / $this->servers);
    }
}

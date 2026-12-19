<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

use JustinHoltWeb\Heat\Data\Resources;
use JustinHoltWeb\Heat\Data\Workload;

/**
 * Turns "this is what a request costs" and "this is what the machine has" into "this is what
 * happens at ten thousand visitors".
 *
 * The model is deliberately two layers, and the split is the whole design:
 *
 * **The ceiling is arithmetic.** If a request occupies one of m things for D seconds, the system
 * cannot complete more than m/D requests per second. That is operational law — it holds for any
 * arrival pattern, any scheduler, any traffic shape, and it needs no assumptions whatsoever. Heat
 * computes it for every finite resource a request touches and reports the smallest. This is the
 * number to bet on.
 *
 * **The latency is a model.** How bad it gets *before* the ceiling depends on how requests bunch
 * up, and that needs a queueing assumption: M/M/c, solved through {@see ErlangC}. It is an
 * approximation, and it is the right one — a resource with c servers and Poisson-ish arrivals is
 * precisely what an FPM pool is — but it is an approximation, and Heat says so rather than
 * presenting it in the same voice as the ceiling.
 *
 * The two are tied together by treating the site as a **closed** system: a fixed population of N
 * people, each of whom pauses for Z seconds and then makes one request. That choice matters more
 * than any coefficient in here. An open model — "assume 900 requests per second arrive" — has no
 * answer at all past saturation; the queue length goes to infinity and the prediction becomes the
 * word "infinity", which is both true and useless. Real visitors are a closed population: when the
 * site gets slow they wait, so they click less often, so the arrival rate falls. That feedback is
 * what makes the numbers past the ceiling finite and, more importantly, what makes them match what
 * actually happens — throughput flattens, latency climbs linearly, and the site does not so much
 * explode as grind.
 */
final class CapacityModel
{
    public const CENTER_WORKERS = 'workers';

    public const CENTER_CPU = 'cpu';

    public const CENTER_DATABASE = 'database';

    public const CENTER_DB_CONNECTIONS = 'db-connections';

    /** Above this share of the binding resource, requests are queueing enough to notice. */
    public const UTILIZATION_QUEUEING = 0.70;

    /** Above this, the site is not degrading gracefully any more. */
    public const UTILIZATION_FAILING = 0.95;

    /** A request taking this many times its idle-server time counts as queueing, whatever the utilisation says. */
    public const SLOWDOWN_QUEUEING = 2.0;

    /**
     * Turning a mean response time into percentiles.
     *
     * Response time is two things added together, and they have very different shapes. The service
     * part — actually running the request — is roughly lognormal and fairly tight; its median sits
     * a little under the mean and its 95th a little over. The waiting part is a queue, and a queue
     * is close to exponential, whose median is 0.693 of its mean and whose 95th is 3 times it.
     * Splitting them and recombining is why Heat's p95 grows sharply as the queue appears rather
     * than tracking the mean at a fixed multiple, which is what a single blanket factor would do
     * and what would make the interesting part of the curve the wrong shape.
     */
    public const P50_SERVICE_FACTOR = 0.85;

    public const P95_SERVICE_FACTOR = 1.6;

    public const P50_WAIT_FACTOR = 0.693;

    public const P95_WAIT_FACTOR = 3.0;

    /** Upper bound of the user search. Beyond this Heat stops claiming to know anything. */
    private const SEARCH_CEILING = 1000000;

    /** @var list<int> */
    public const DEFAULT_LADDER = [10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000, 25000, 50000];

    /** @var list<ServiceCenter>|null */
    private ?array $centers = null;

    /** @var list<Bottleneck>|null */
    private ?array $bottlenecks = null;

    public function __construct(
        private readonly Resources $resources,
        private readonly Workload $workload,
    ) {}

    /**
     * Every finite resource a request has to get through.
     *
     * @return list<ServiceCenter>
     */
    public function centers(): array
    {
        if ($this->centers !== null) {
            return $this->centers;
        }

        $memoryPerWorker = $this->workload->workerMemoryMb();
        $workers = $this->resources->effectiveWorkers($memoryPerWorker);

        $workerNote = $this->resources->isOverProvisioned($memoryPerWorker)
            ? sprintf(
                'pm.max_children is %d, but %s of RAM at %s per request supports %d',
                $this->resources->phpWorkers,
                self::formatMb($this->resources->availableMemoryMb),
                self::formatMb($memoryPerWorker),
                $workers,
            )
            : sprintf('%d concurrent PHP requests', $workers);

        // CPU spent on the database counts against the web tier's cores only when the database is
        // on the same machine. On a separate host it is somebody else's problem — specifically the
        // database centre's, which already charges the full query time.
        $databaseCpu = $this->resources->databaseSharesHost
            ? $this->workload->databaseSeconds() * Workload::DB_CPU_FRACTION
            : 0.0;

        $this->centers = [
            new ServiceCenter(
                key: self::CENTER_WORKERS,
                label: 'PHP workers',
                servers: (float) $workers,
                demandSeconds: $this->workload->workerSeconds(),
                phrase: 'the PHP worker pool',
                capacityNote: $workerNote,
                estimated: ! $this->resources->wasRead('phpWorkers'),
            ),
            new ServiceCenter(
                key: self::CENTER_CPU,
                label: 'CPU',
                servers: $this->resources->cpuCores,
                demandSeconds: $this->workload->cpuSeconds() + $databaseCpu,
                phrase: 'CPU',
                capacityNote: sprintf('%s cores available to the web tier', self::formatCores($this->resources->cpuCores)),
                estimated: ! $this->resources->wasRead('cpuCores'),
            ),
            new ServiceCenter(
                key: self::CENTER_DATABASE,
                label: 'Database',
                servers: $this->resources->dbCores,
                demandSeconds: $this->workload->databaseSeconds(),
                phrase: 'the database',
                capacityNote: sprintf('about %s queries running at once', self::formatCores($this->resources->dbCores)),
                estimated: ! $this->resources->wasRead('dbCores'),
            ),
            new ServiceCenter(
                key: self::CENTER_DB_CONNECTIONS,
                label: 'Database connections',
                servers: (float) $this->resources->usableDbConnections(),
                // A Craft request opens its connection early and holds it until the response is
                // sent, so the connection is occupied for the whole request rather than only while
                // a query is running. Charging it query time instead would make this limit look
                // dozens of times further away than it is.
                demandSeconds: $this->workload->workerSeconds(),
                phrase: 'the database connection limit',
                capacityNote: sprintf(
                    '%d of %d connections usable',
                    $this->resources->usableDbConnections(),
                    $this->resources->dbMaxConnections,
                ),
                estimated: ! $this->resources->wasRead('dbMaxConnections'),
            ),
        ];

        return $this->centers;
    }

    /**
     * Requests per second the machine can complete at best: the smallest ceiling among the
     * resources. INF when the modelled traffic touches no finite resource at all — which happens
     * only when every scenario is served from a cache in front of PHP.
     */
    public function maxThroughput(): float
    {
        $ceiling = INF;

        foreach ($this->centers() as $center) {
            $ceiling = min($ceiling, $center->ceiling());
        }

        return $ceiling;
    }

    /**
     * The resources that give out, in the order they give out, each with its remediation.
     *
     * @return list<Bottleneck>
     */
    public function bottlenecks(): array
    {
        if ($this->bottlenecks !== null) {
            return $this->bottlenecks;
        }

        $centers = array_values(array_filter(
            $this->centers(),
            static fn (ServiceCenter $center): bool => is_finite($center->ceiling()),
        ));

        usort($centers, static fn (ServiceCenter $a, ServiceCenter $b): int => $a->ceiling() <=> $b->ceiling());

        $bottlenecks = [];

        foreach ($centers as $index => $center) {
            $advice = Remediation::for($center, $this->resources, $this->workload, $centers[$index + 1] ?? null);

            $bottlenecks[] = new Bottleneck(
                center: $center,
                rank: $index + 1,
                title: $advice['title'],
                summary: $advice['summary'],
                steps: $advice['steps'],
            );
        }

        return $this->bottlenecks = $bottlenecks;
    }

    public function bottleneck(): ?Bottleneck
    {
        return $this->bottlenecks()[0] ?? null;
    }

    /**
     * Requests per second actually completed with $users people on the site.
     *
     * Solved rather than computed. The unknown appears on both sides — the request rate depends on
     * how long people wait, and how long they wait depends on the request rate — so this finds the
     * rate where the two agree, by bisection on
     *
     *     f(x) = x - N / (Z + S + W(x))
     *
     * which is strictly increasing, negative at zero and positive at the ceiling, so it has exactly
     * one root and bisection cannot miss it. Fixed-point iteration would also converge, most of the
     * time; near saturation the wait term is steep enough that "most of the time" is not a property
     * worth having in the part of the curve everybody actually reads.
     */
    public function throughputAt(int $users): float
    {
        if ($users < 1) {
            return 0.0;
        }

        $ceiling = $this->maxThroughput();
        $thinkTime = max(0.0, $this->workload->thinkTimeSeconds);
        $service = $this->workload->serviceSeconds();
        $unloaded = $users / max(1e-9, $thinkTime + $service);

        // Nothing to queue for: every scenario is served ahead of PHP, or the mix is empty.
        if (! is_finite($ceiling)) {
            return $unloaded;
        }

        if ($ceiling <= 0.0) {
            return 0.0;
        }

        // Below the ceiling with room to spare and no queue worth modelling.
        if ($unloaded <= $ceiling * 1e-6) {
            return $unloaded;
        }

        $low = 0.0;
        $high = min($unloaded, $ceiling * (1 - 1e-9));

        for ($i = 0; $i < 100; $i++) {
            $mid = ($low + $high) / 2;
            $response = $service + $this->waitAt($mid);
            $implied = $users / max(1e-9, $thinkTime + $response);

            if ($mid > $implied) {
                $high = $mid;
            } else {
                $low = $mid;
            }
        }

        return ($low + $high) / 2;
    }

    /**
     * Mean seconds a request waits before it can run, at a given throughput.
     *
     * The worst single queue, not the sum of them. Adding the waits from every centre would count
     * the same delay several times over — a request is not queueing for CPU *and* for a worker
     * *and* for a connection as three stacked delays; it is stuck behind whichever one it cannot
     * get, and the others are idle underneath it while it waits. Taking the maximum rather than
     * assuming the binding centre wins matters at moderate load, where a resource with a small
     * ceiling but very few servers can queue harder than a resource with a smaller ceiling and
     * hundreds: with c servers the wait falls off roughly as 1/(c - a), so eight workers at 70%
     * queue noticeably while a hundred and fifty connections at 75% barely queue at all.
     */
    private function waitAt(float $throughput): float
    {
        $wait = 0.0;

        foreach ($this->centers() as $center) {
            if (! is_finite($center->ceiling())) {
                continue;
            }

            $servers = $center->queueServers();
            $demand = $center->queueDemand();
            $offered = min($throughput * $demand, $servers * (1 - 1e-9));

            $wait = max($wait, ErlangC::meanWait($servers, $offered, $demand));
        }

        return $wait;
    }

    /**
     * The ladder.
     *
     * @param  list<int>|null  $userCounts  Defaults to {@see DEFAULT_LADDER}.
     */
    public function project(?array $userCounts = null): Projection
    {
        // Without this the ladder can step straight from comfortable to falling over — 250 visitors
        // fine, 500 in ruins — and hide the entire region a reader is trying to find. The two
        // boundaries are computed anyway; putting them on the ladder costs nothing and is the only
        // way the interesting part is guaranteed to appear.
        $comfortable = $this->comfortableUsers();
        $breaking = $this->breakingUsers();

        $ladder = $userCounts ?? array_merge(self::DEFAULT_LADDER, array_filter([
            $comfortable,
            // A rung inside the queueing band. Without it the table can show the last comfortable
            // load and the first broken one and nothing in between, which reads as a cliff — when
            // what is actually there is the slow, recoverable degradation that is the entire
            // difference between a site that is struggling and a site that is down.
            $breaking !== null && $breaking > $comfortable + 1 ? intdiv($comfortable + $breaking, 2) : null,
            $breaking,
        ], static fn (?int $users): bool => $users !== null && $users > 0));

        $ladder = array_values(array_unique($ladder));
        sort($ladder);

        $rows = [];

        foreach ($ladder as $users) {
            $rows[] = $this->row((int) $users);
        }

        return new Projection(
            resources: $this->resources,
            workload: $this->workload,
            rows: $rows,
            centers: $this->centers(),
            bottlenecks: $this->bottlenecks(),
            maxThroughput: $this->maxThroughput(),
            baselineSeconds: $this->workload->serviceSeconds(),
            comfortableUsers: $this->comfortableUsers(),
            breakingUsers: $this->breakingUsers(),
            assumptions: $this->assumptions(),
            warnings: $this->warnings(),
        );
    }

    public function row(int $users): ProjectionRow
    {
        $thinkTime = max(0.0, $this->workload->thinkTimeSeconds);
        $service = $this->workload->serviceSeconds();
        $ceiling = $this->maxThroughput();

        $throughput = $this->throughputAt($users);
        $offered = $users / max(1e-9, $thinkTime + $service);

        // Little's law, turned around: N people each spending Z thinking and R waiting complete
        // N / (Z + R) requests per second, so R follows from a throughput already believed in.
        $mean = $throughput > 0.0 ? max($service, $users / $throughput - $thinkTime) : INF;
        $wait = max(0.0, $mean - $service);

        $p50 = self::P50_SERVICE_FACTOR * $service + self::P50_WAIT_FACTOR * $wait;
        $p95 = self::P95_SERVICE_FACTOR * $service + self::P95_WAIT_FACTOR * $wait;

        $utilization = is_finite($ceiling) && $ceiling > 0.0 ? $throughput / $ceiling : 0.0;

        $inFlight = is_finite($mean) ? $throughput * $mean : INF;
        $workers = $this->workerCount();
        $queued = max(0.0, $inFlight - $workers);

        $notes = [];
        $verdict = Verdict::Ok;

        if ($utilization >= self::UTILIZATION_QUEUEING || ($service > 0 && $mean >= $service * self::SLOWDOWN_QUEUEING)) {
            $verdict = Verdict::Queueing;
        }

        if ($utilization >= self::UTILIZATION_FAILING) {
            $verdict = Verdict::Failing;
            $notes[] = sprintf(
                '%s is effectively saturated; throughput has stopped rising and only the wait is growing.',
                ucfirst($this->bottleneck()?->center->phrase() ?? 'the binding resource'),
            );
        }

        if ($p95 >= $this->resources->requestTimeoutSeconds) {
            $verdict = Verdict::Failing;
            $notes[] = sprintf(
                'One request in twenty passes the %ss request timeout — those become 504s, not slow pages.',
                self::formatSeconds($this->resources->requestTimeoutSeconds),
            );
        }

        if ($queued > $this->resources->listenBacklog) {
            $verdict = Verdict::Failing;
            $notes[] = sprintf(
                'About %s requests are waiting for a worker against a listen backlog of %d — past that the socket refuses connections and visitors get a 502.',
                number_format($queued),
                $this->resources->listenBacklog,
            );
        }

        return new ProjectionRow(
            users: $users,
            throughput: $throughput,
            offeredThroughput: $offered,
            utilization: $utilization,
            meanSeconds: $mean,
            p50Seconds: $p50,
            p95Seconds: $p95,
            inFlight: $inFlight,
            queued: $queued,
            verdict: $verdict,
            bottleneckKey: $this->bottleneck()?->key() ?? '',
            notes: $notes,
        );
    }

    /** Most simultaneous people the site serves without anyone queueing. */
    public function comfortableUsers(): int
    {
        return $this->searchUsers(static fn (ProjectionRow $row): bool => $row->verdict === Verdict::Ok);
    }

    /** Fewest simultaneous people at which the site stops serving properly, if it ever does. */
    public function breakingUsers(): ?int
    {
        $limit = $this->searchUsers(static fn (ProjectionRow $row): bool => $row->verdict !== Verdict::Failing);

        if ($limit >= self::SEARCH_CEILING) {
            return null;
        }

        return $limit + 1;
    }

    /**
     * Largest user count for which $predicate still holds.
     *
     * Binary search is safe here because every verdict boundary is monotonic in the user count:
     * utilisation, response time and queue depth all rise with N and never come back down, so once
     * a rung fails, every rung above it fails too.
     *
     * @param  callable(ProjectionRow): bool  $predicate
     */
    private function searchUsers(callable $predicate): int
    {
        if (! $predicate($this->row(1))) {
            return 0;
        }

        $low = 1;
        $high = self::SEARCH_CEILING;

        if ($predicate($this->row($high))) {
            return $high;
        }

        while ($high - $low > 1) {
            $mid = intdiv($low + $high, 2);

            if ($predicate($this->row($mid))) {
                $low = $mid;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    private function workerCount(): float
    {
        foreach ($this->centers() as $center) {
            if ($center->key === self::CENTER_WORKERS) {
                return $center->servers;
            }
        }

        return 1.0;
    }

    /** @return list<string> */
    private function assumptions(): array
    {
        $assumptions = [
            sprintf(
                'Visitors pause %s between page views. Simultaneous *visitors* and simultaneous *requests* differ by roughly that factor, and it is the single number that most changes the answer.',
                self::formatSeconds($this->workload->thinkTimeSeconds).'s',
            ),
            sprintf(
                'Traffic mix: %s.',
                implode(', ', array_map(
                    static fn (string $key, float $share): string => sprintf('%d%% %s', (int) round($share * 100), $key),
                    array_keys($this->workload->shares()),
                    array_values($this->workload->shares()),
                )),
            ),
            'The ceiling is operational law and holds regardless of traffic shape. The response times below it come from an M/M/c queue, which assumes arrivals are independent — bursty traffic will be worse than shown, and steady traffic slightly better.',
        ];

        if ($this->resources->databaseSharesHost) {
            $assumptions[] = sprintf(
                'The database shares this machine, so %d%% of its busy time is charged to the web tier’s CPU as well.',
                (int) round(Workload::DB_CPU_FRACTION * 100),
            );
        }

        $assumptions[] = sprintf(
            'Worker memory is taken as the %s an average PHP-served request needs; proxy-cache hits are excluded, since they never allocate a worker.',
            self::formatMb($this->workload->workerMemoryMb()),
        );

        return $assumptions;
    }

    /** @return list<string> */
    private function warnings(): array
    {
        $warnings = [];

        $estimated = $this->workload->estimatedCosts();

        if ($estimated !== []) {
            $warnings[] = sprintf(
                'Never measured: %s. These costs are assumptions, so every number here is a shape rather than a figure — run a measurement pass before betting on it.',
                implode(', ', array_map(static fn ($cost): string => $cost->label, $estimated)),
            );
        }

        $guessed = $this->resources->guessedFields();

        if ($guessed !== []) {
            $warnings[] = sprintf(
                'Heat could not read %s from this machine and inferred %s. If you know what production actually runs, set the numbers explicitly.%s',
                implode(', ', $guessed),
                count($guessed) === 1 ? 'it' : 'them',
                in_array('phpWorkers', $guessed, true)
                    ? ' The worker count is the one to set first — it moves the ceiling further than anything else here.'
                    : '',
            );
        }

        $peak = $this->workload->peakMemoryMb();
        $mean = $this->workload->workerMemoryMb();

        if ($mean > 0 && $peak > $mean * 2) {
            $warnings[] = sprintf(
                'The hungriest modelled request needs %s against an average of %s. The pool is sized on the average, so enough expensive requests arriving together can still exhaust RAM at loads this projection calls comfortable.',
                self::formatMb($peak),
                self::formatMb($mean),
            );
        }

        if (! is_finite($this->maxThroughput())) {
            $warnings[] = 'Every modelled request is served ahead of PHP, so this predicts the behaviour of your cache and says nothing at all about what the origin can take. Add an uncached scenario to learn anything about the server.';
        }

        if ($this->resources->isOverProvisioned($mean)) {
            $warnings[] = sprintf(
                'pm.max_children (%d) is larger than RAM supports (%d). Heat models the smaller number, because the larger one does not describe a machine that can exist — under load the pool will fork past available memory rather than queueing.',
                $this->resources->phpWorkers,
                $this->resources->memoryLimitedWorkers($mean),
            );
        }

        return $warnings;
    }

    private static function formatMb(float $value): string
    {
        return $value >= 1024
            ? number_format($value / 1024, 1).' GB'
            : number_format($value, 0).' MB';
    }

    private static function formatCores(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }

    private static function formatSeconds(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1), '0'), '.');
    }
}

<?php

namespace justinholtweb\heat\services;

use Craft;
use craft\base\Component;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use GuzzleHttp\RequestOptions;
use justinholtweb\heat\measure\Aggregate;
use justinholtweb\heat\measure\TestUser;
use justinholtweb\heat\measure\WorkProbe;
use justinholtweb\heat\models\Measurement;
use justinholtweb\heat\models\MeasurementRun;
use justinholtweb\heat\models\Presets;
use justinholtweb\heat\models\ScenarioCost;
use justinholtweb\heat\models\Settings;
use justinholtweb\heat\Plugin;
use justinholtweb\heat\web\Probe;
use Throwable;

/**
 * The measurement pass: what a request on this site actually costs.
 *
 * **This is not a load test, and the distinction is the whole design.** The capacity model needs
 * *service demand* — how long one request occupies a worker with nothing else in the way — and then
 * does the extrapolation itself, rigorously. Measuring under load would give a number contaminated
 * by queueing, which the model would then queue a second time; and a load generator running on the
 * machine it is testing competes for the very workers it is trying to count. So requests go out one
 * at a time, a few dozen in total, and the site never notices. A pass is safe to run on production
 * in a way a load test never is, which matters, because production is the only machine whose answer
 * anybody wanted.
 *
 * What it does measure, per scenario: wall time, real CPU time, database time and query count, peak
 * memory, and whether anything on the origin ran at all. Split across two passes because the query
 * profiler is not free — see {@see Aggregate}.
 */
class Measure extends Component
{
    /** Scenarios measured over HTTP, in the order they run. */
    public const HTTP_SCENARIOS = [
        Presets::SCENARIO_ANON_UNCACHED,
        Presets::SCENARIO_ANON_CACHED,
        Presets::SCENARIO_USER,
    ];

    /** Endpoint used to price a Craft request that does nothing else. */
    private const FLOOR_PATH = 'actions/users/session-info';

    private float $startedAt = 0.0;
    private int $requests = 0;
    private int $failures = 0;

    /**
     * Distinct reasons requests failed, and how often each happened.
     *
     * A pass that reports "9 of 12 requests failed" and stops has told the operator nothing they can
     * act on — the useful half is always *why*, and it is nearly always one reason repeated. Kept as
     * a tally rather than a list so a hundred identical timeouts read as one line.
     *
     * @var array<string, int>
     */
    private array $failureReasons = [];

    /** @var list<string> */
    private array $notes = [];

    /** @var list<string> */
    private array $skipped = [];

    /**
     * Runs a pass and returns everything it found.
     *
     * @param callable(string, string): void|null $progress Called with (scenario, message).
     */
    public function run(?callable $progress = null): MeasurementRun
    {
        /** @var Settings $settings */
        $settings = Plugin::getInstance()->getSettings();

        $this->startedAt = microtime(true);
        $this->requests = 0;
        $this->failures = 0;
        $this->failureReasons = [];
        $this->notes = [];
        $this->skipped = [];

        $this->guardEnvironment($settings);
        $this->noteEnvironment();

        // A previous run may have been killed between creating a throwaway and deleting it. Clearing
        // first, every time, is what stops that becoming a pile.
        $orphans = TestUser::purgeOrphans() + WorkProbe::purgeOrphans();

        if ($orphans > 0) {
            $this->notes[] = sprintf('Cleared %d leftover probe record(s) from an earlier run that did not finish.', $orphans);
        }

        /** @var Targets $targets */
        $targets = Plugin::getInstance()->targets;

        $pages = $targets->pages();

        if ($pages === []) {
            throw new \RuntimeException('Heat could not find any pages on this site to measure.');
        }

        $client = $this->client($settings);
        $samples = [];

        $floor = $this->measureFloor($client, $targets, $settings, $progress);

        try {
            $samples = array_merge(
                $samples,
                $this->measureAnonymous($client, $targets, $pages, $settings, $progress),
                $this->measureLoggedIn($client, $pages, $settings, $progress),
                $this->measureWork($floor, $settings, $progress),
            );
        } catch (Throwable $e) {
            $this->notes[] = 'The pass stopped early: ' . $e->getMessage();
        }

        return $this->assemble($samples, $floor);
    }

    /**
     * Refuses to run on production unless explicitly allowed.
     *
     * A pass is gentle — a few dozen sequential requests — but it does create and delete records, and
     * "gentle" is a judgement somebody else's site owner is entitled to make for themselves.
     */
    private function guardEnvironment(Settings $settings): void
    {
        $environment = strtolower((string)Craft::$app->env);

        $looksLikeProduction = in_array($environment, ['production', 'prod', 'live'], true);

        if ($looksLikeProduction && !$settings->allowProduction) {
            throw new \RuntimeException(
                'This is the ' . $environment . ' environment, and runs on production are switched off. '
                . 'A pass sends a few dozen sequential requests and creates and deletes a throwaway account — '
                . 'gentle, but not something to start without meaning to. Turn it on in Heat’s settings.',
            );
        }
    }

    private function noteEnvironment(): void
    {
        if (Craft::$app->getConfig()->getGeneral()->devMode) {
            $this->notes[] = 'devMode was on. Every figure here describes a site logging every query and recompiling templates on each request — several times slower than the same code in production, and not a basis for planning capacity.';
        }

        if (!\justinholtweb\heat\measure\Meter::canMeasureCpu()) {
            $this->notes[] = 'This host does not allow getrusage(), so CPU time could not be measured. Everything that is not database time is reported as “blocked on something else”, which will overstate how much of the load is waiting rather than working.';
        }
    }

    private function client(Settings $settings): Client
    {
        return Craft::createGuzzleClient([
            RequestOptions::TIMEOUT => 30,
            RequestOptions::CONNECT_TIMEOUT => 10,
            RequestOptions::HTTP_ERRORS => false,
            RequestOptions::ALLOW_REDIRECTS => false,
            RequestOptions::VERIFY => $settings->verifyTls,
            RequestOptions::HEADERS => [
                'User-Agent' => 'Heat/5.0 (+capacity measurement)',
                // Nothing Heat requests should ever be written into a shared cache as though a
                // visitor had asked for it.
                'Cache-Control' => 'no-store',
            ],
        ]);
    }

    /**
     * What a Craft request costs before it does anything of its own.
     *
     * Measured against the session-info endpoint, which routes, boots and answers without rendering
     * a template or running an element query. Interesting by itself — "a request costs 28ms before
     * your templates start" is a number most people have never seen — and load-bearing for the
     * in-process probes, which measure work that arrives as a request but is not one.
     *
     * @param callable(string, string): void|null $progress
     */
    private function measureFloor(Client $client, Targets $targets, Settings $settings, ?callable $progress): float
    {
        $base = $targets->baseUrl();

        if ($base === null) {
            return 0.0;
        }

        $url = $base . self::FLOOR_PATH;

        $progress && $progress('floor', 'Pricing a bare Craft request');

        $samples = $this->sample(
            $client,
            'floor',
            [$url],
            $settings,
            null,
            max(3, (int)ceil($settings->samplesPerScenario / 2)),
            0,
            // session-info refuses outright — with a 400, not a redirect — unless the caller says it
            // accepts JSON. Worth knowing before writing anything that calls a Craft action endpoint
            // expecting it to behave like a page.
            ['Accept' => 'application/json'],
        );

        $usable = array_filter($samples, static fn(Measurement $m): bool => $m->isUsable() && !$m->servedByProxy);

        if ($usable === []) {
            $this->notes[] = 'Could not price a bare Craft request, so the editor and queue figures cover only the work itself and not the request that carries it — they will be understated.';

            return 0.0;
        }

        return Aggregate::trimmedMean(array_map(static fn(Measurement $m): float => $m->wallMs, array_values($usable)));
    }

    /**
     * @param list<string> $pages
     * @param callable(string, string): void|null $progress
     * @return list<Measurement>
     */
    private function measureAnonymous(Client $client, Targets $targets, array $pages, Settings $settings, ?callable $progress): array
    {
        $nonce = bin2hex(random_bytes(8));

        $progress && $progress(Presets::SCENARIO_ANON_UNCACHED, 'Measuring pages Craft has to render');

        $uncached = $this->sample(
            $client,
            Presets::SCENARIO_ANON_UNCACHED,
            $targets->cacheBusted($pages, $nonce),
            $settings,
            null,
        );

        $progress && $progress(Presets::SCENARIO_ANON_CACHED, 'Measuring pages as a visitor gets them');

        $cached = $this->sample(
            $client,
            Presets::SCENARIO_ANON_CACHED,
            $pages,
            $settings,
            null,
        );

        return array_merge($uncached, $cached);
    }

    /**
     * @param list<string> $pages
     * @param callable(string, string): void|null $progress
     * @return list<Measurement>
     */
    private function measureLoggedIn(Client $client, array $pages, Settings $settings, ?callable $progress): array
    {
        $progress && $progress(Presets::SCENARIO_USER, 'Measuring the same pages signed in');

        $account = null;
        $jar = new CookieJar();

        try {
            $account = TestUser::create();

            if (!$this->signIn($client, $jar, $account, $settings)) {
                return [];
            }

            return $this->sample($client, Presets::SCENARIO_USER, $pages, $settings, $jar);
        } catch (Throwable $e) {
            $this->skipped[] = 'user — ' . $e->getMessage();

            return [];
        } finally {
            $account?->destroy();
        }
    }

    /**
     * Signs the throwaway account in through the ordinary login action.
     */
    private function signIn(Client $client, CookieJar $jar, TestUser $account, Settings $settings): bool
    {
        /** @var Targets $targets */
        $targets = Plugin::getInstance()->targets;
        $base = $targets->baseUrl();

        if ($base === null) {
            return false;
        }

        $info = $client->get($base . self::FLOOR_PATH, [
            RequestOptions::COOKIES => $jar,
            RequestOptions::HEADERS => ['Accept' => 'application/json'],
        ]);

        $token = json_decode((string)$info->getBody(), true)['csrfTokenValue'] ?? null;

        if (!is_string($token)) {
            return false;
        }

        $response = $client->post($base . 'actions/users/login', [
            RequestOptions::COOKIES => $jar,
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                'X-Requested-With' => 'XMLHttpRequest',
            ],
            RequestOptions::FORM_PARAMS => [
                'loginName' => $account->username,
                'password' => $account->password,
                Craft::$app->getConfig()->getGeneral()->csrfTokenName => $token,
            ],
        ]);

        $this->requests += 2;

        if ($response->getStatusCode() !== 200) {
            return false;
        }

        // Verified by asking the site who it thinks we are, rather than by reading the login
        // response. Craft's JSON login payload has changed shape between versions and carries no
        // field that reliably means "you are signed in"; the session endpoint answers the actual
        // question, and answers it the same way in every version.
        $check = $client->get($base . self::FLOOR_PATH, [
            RequestOptions::COOKIES => $jar,
            RequestOptions::HEADERS => ['Accept' => 'application/json'],
        ]);

        $this->requests++;

        $info = json_decode((string)$check->getBody(), true);

        if (!is_array($info)) {
            return false;
        }

        $signedIn = ($info['isGuest'] ?? true) === false || !empty($info['id']);

        if (!$signedIn) {
            $this->skipped[] = sprintf(
                'user — the throwaway account could not sign in (login returned %d). A site with two-factor authentication, a required user field or a custom login flow will do this; the logged-in path is the expensive one, so it is worth setting up a way to measure it.',
                $response->getStatusCode(),
            );
        }

        return $signedIn;
    }

    /**
     * @param callable(string, string): void|null $progress
     * @return list<Measurement>
     */
    private function measureWork(float $floorMs, Settings $settings, ?callable $progress): array
    {
        if (!Plugin::getInstance()->isPro()) {
            $this->skipped[] = 'editor and queue — modelling the people running the site is a Pro feature. The ceiling below therefore describes visitor traffic only, and a site with editors working in it will reach it sooner.';

            return [];
        }

        $timing = $settings->samplesPerScenario;
        $composition = max(1, (int)ceil($settings->samplesPerScenario / 2));

        $progress && $progress(Presets::SCENARIO_EDITOR, 'Timing an entry save');
        $editor = WorkProbe::editorSaves(Presets::SCENARIO_EDITOR, $timing, $composition, $floorMs);

        $progress && $progress(Presets::SCENARIO_QUEUE, 'Timing a queue job');
        $queue = WorkProbe::queueJobs(Presets::SCENARIO_QUEUE, $timing, $composition, $floorMs);

        return array_merge($editor, $queue);
    }

    /**
     * Requests the given URLs, warming up first, in both measurement modes.
     *
     * One request at a time, on purpose. See the class docblock.
     *
     * @param list<string> $urls
     * @return list<Measurement>
     */
    private function sample(
        Client $client,
        string $scenario,
        array $urls,
        Settings $settings,
        ?CookieJar $jar,
        ?int $timingSamples = null,
        ?int $warmup = null,
        array $headers = [],
    ): array {
        if ($urls === []) {
            return [];
        }

        $timingSamples ??= $settings->samplesPerScenario;
        $compositionSamples = max(1, (int)ceil($timingSamples / 2));
        $warmup ??= $settings->warmupRequests;

        $measurements = [];
        $index = 0;

        for ($i = 0; $i < $warmup; $i++) {
            $this->request($client, $scenario, $urls[$index++ % count($urls)], Measurement::MODE_TIMING, $jar, $headers);
        }

        foreach ([
            [Measurement::MODE_TIMING, $timingSamples],
            [Measurement::MODE_COMPOSITION, $compositionSamples],
        ] as [$mode, $count]) {
            for ($i = 0; $i < $count; $i++) {
                if ($this->outOfBudget($settings)) {
                    return $measurements;
                }

                $measurements[] = $this->request($client, $scenario, $urls[$index++ % count($urls)], $mode, $jar, $headers);
            }
        }

        return $measurements;
    }

    /**
     * @param array<string, string> $headers
     */
    private function request(
        Client $client,
        string $scenario,
        string $url,
        string $mode,
        ?CookieJar $jar,
        array $headers = [],
    ): Measurement {
        $options = [
            RequestOptions::HEADERS => [Probe::HEADER => Probe::mint($mode)] + $headers,
        ];

        if ($jar !== null) {
            $options[RequestOptions::COOKIES] = $jar;
        }

        $startedAt = microtime(true);

        try {
            $response = $client->get($url, $options);
        } catch (Throwable $e) {
            $this->requests++;
            $this->recordFailure($this->describe($e));

            return Measurement::failed($scenario, $mode, $url, $e->getMessage());
        }

        $this->requests++;

        $clientMs = (microtime(true) - $startedAt) * 1000;
        $status = $response->getStatusCode();

        if ($status < 200 || $status >= 400) {
            $this->recordFailure(sprintf('HTTP %d', $status));
        }

        $header = $response->getHeaderLine(Probe::METRICS_HEADER);
        $metrics = null;

        if ($header !== '') {
            $decoded = json_decode((string)base64_decode($header, true), true);
            $metrics = is_array($decoded) ? $decoded : null;
        }

        return Measurement::fromResponse($scenario, $mode, $url, $status, $clientMs, $metrics);
    }

    private function recordFailure(string $reason): void
    {
        $this->failures++;
        $this->failureReasons[$reason] = ($this->failureReasons[$reason] ?? 0) + 1;
    }

    /**
     * A failure reason short enough to tally and specific enough to act on.
     *
     * Guzzle's exception messages carry the full request, the full response body and a stack of
     * context; a hundred of them would bury the report. The first line is where the actual cause
     * lives — "cURL error 60: SSL certificate problem" — and that is the part somebody can fix.
     */
    private function describe(Throwable $e): string
    {
        $message = trim(explode(PHP_EOL, $e->getMessage())[0]);

        return mb_substr($message, 0, 160);
    }

    /**
     * Whether the pass has spent its budget, in requests, seconds or patience.
     */
    private function outOfBudget(Settings $settings): bool
    {
        if ($this->requests >= $settings->maxRequests) {
            $this->notes[] = sprintf('Stopped at the %d-request limit; some scenarios have fewer samples than asked for.', $settings->maxRequests);

            return true;
        }

        if (microtime(true) - $this->startedAt >= $settings->maxRunSeconds) {
            $this->notes[] = sprintf('Stopped at the %d-second time budget; some scenarios have fewer samples than asked for.', $settings->maxRunSeconds);

            return true;
        }

        // Past a certain error rate the pass is no longer measuring the site, it is measuring the
        // error page — and doing so while whatever is wrong gets no quieter.
        if ($this->requests >= 10 && ($this->failures / $this->requests) > $settings->abortErrorRate) {
            $this->notes[] = sprintf(
                'Stopped: %d of %d requests failed, past the %d%% abort threshold. Nothing measured after that point would describe the site. %s',
                $this->failures,
                $this->requests,
                (int)round($settings->abortErrorRate * 100),
                $this->failureSummary(),
            );

            return true;
        }

        return false;
    }

    /**
     * The failures, tallied, most common first.
     */
    private function failureSummary(): string
    {
        if ($this->failureReasons === []) {
            return '';
        }

        arsort($this->failureReasons);

        $parts = [];

        foreach ($this->failureReasons as $reason => $count) {
            $parts[] = sprintf('%s (×%d)', $reason, $count);
        }

        return 'What went wrong: ' . implode('; ', $parts) . '.';
    }

    /**
     * @param list<Measurement> $samples
     */
    private function assemble(array $samples, float $floorMs): MeasurementRun
    {
        $scenarios = Presets::scenarios();
        $costs = [];
        $spreads = [];

        foreach ($scenarios as $key => $preset) {
            $mine = array_values(array_filter($samples, static fn(Measurement $m): bool => $m->scenario === $key));

            if ($mine === []) {
                continue;
            }

            $spreads[$key] = Aggregate::spread($mine);
            $cost = Aggregate::cost($key, $preset->label, $preset->actor, $mine);

            if ($cost !== null) {
                $costs[$key] = $cost;
            }
        }

        $this->noteCacheOutcome($costs);

        // Reported whether or not the pass aborted: a run that limped to the end with a third of its
        // requests failing is not a run to plan against either.
        if ($this->failureReasons !== []) {
            $this->notes[] = sprintf(
                '%d of %d requests did not come back usable. %s',
                $this->failures,
                $this->requests,
                $this->failureSummary(),
            );
        }

        return new MeasurementRun(
            costs: $costs,
            samples: $samples,
            spreads: $spreads,
            notes: $this->notes,
            skipped: $this->skipped,
            requestFloorMs: $floorMs,
            durationSeconds: microtime(true) - $this->startedAt,
            requests: $this->requests,
            aborted: $this->failures > 0 && $this->requests > 0 && ($this->failures / $this->requests) > 0.5,
        );
    }

    /**
     * Says what the cache actually did, which is rarely what anyone expects.
     *
     * @param array<string, ScenarioCost> $costs
     */
    private function noteCacheOutcome(array $costs): void
    {
        $cached = $costs[Presets::SCENARIO_ANON_CACHED] ?? null;
        $uncached = $costs[Presets::SCENARIO_ANON_UNCACHED] ?? null;

        if ($cached === null) {
            return;
        }

        if (!$cached->bypassesPhp) {
            $this->notes[] = 'Nothing is answering ahead of PHP: the pages a visitor gets were rendered by Craft, same as the cache-busted ones. Every request therefore costs a worker, which is the single biggest thing standing between this site and a higher ceiling.';

            return;
        }

        if ($uncached !== null && $uncached->bypassesPhp) {
            $this->notes[] = 'Even the cache-busted requests were answered ahead of PHP, so the cache in front is ignoring query strings. That is good for hit rate and it means Heat could not measure what a page costs to render — the origin figures here are not trustworthy.';

            return;
        }

        $this->notes[] = sprintf(
            'Pages a visitor gets are served ahead of PHP in %s, against %s when Craft has to render them. That ratio is the most valuable number on this page.',
            number_format($cached->wallMs, 0) . 'ms',
            $uncached !== null ? number_format($uncached->wallMs, 0) . 'ms' : 'an unmeasured time',
        );
    }
}

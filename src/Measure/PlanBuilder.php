<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure;

use CraftCms\Cms\Cms;
use DateTimeImmutable;
use JustinHoltWeb\Heat\Data\Measurement;
use JustinHoltWeb\Heat\Data\Presets;
use JustinHoltWeb\Heat\Http\Probe;
use JustinHoltWeb\Heat\Models\Settings;
use JustinHoltWeb\Heat\Plugin;
use JustinHoltWeb\Heat\Services\Targets;
use RuntimeException;
use Throwable;

/**
 * Turns the settings and the site into a {@see Plan}.
 *
 * Every number here is the one Heat 5's pass used, so a pass run by `heat-load` and a pass run by the
 * PHP client sample the same pages the same number of times: the floor gets half the samples (at
 * least three) and no warm-up, every other phase gets the configured warm-up and samples, and the
 * composition pass is half the timing pass, rounded up.
 */
class PlanBuilder
{
    /** User agent the built-in PHP client sends. */
    public const string USER_AGENT_PHP = 'Heat/6.0 (+capacity measurement)';

    /** User agent `heat-load` sends. */
    public const string USER_AGENT_BINARY = 'Heat/6.0 (+capacity measurement; heat-load)';

    /** Longest life an exported plan may have. A plan holds a password; an hour is plenty. */
    public const int MAX_TTL = 3600;

    public function __construct(
        private readonly Settings $settings,
        private readonly Targets $targets,
        private readonly Plugin $plugin,
    ) {}

    /**
     * Builds a plan, creating the throwaway account its logged-in phase signs in as.
     *
     * The caller owns the account from here: destroy it in a `finally` once the client has finished,
     * or remember the plan so ingesting its results destroys it.
     *
     * @param  int  $ttl  Seconds until the plan, its tokens and its account expire.
     * @param  bool  $forBinary  Whether `heat-load` will run it, which only changes the user agent.
     *
     * @throws RuntimeException when there is nothing on this site to measure.
     */
    public function build(int $ttl = Probe::TTL_SECONDS, bool $forBinary = true): Plan
    {
        // Exported plans are capped at MAX_TTL by the caller; a local pass may need longer, because
        // its tokens must outlive its whole time budget.
        $ttl = max(60, $ttl);

        // One moment for everything: the plan, its tokens and its account all expire together.
        $now = new DateTimeImmutable('@'.now()->getTimestamp());
        $expiresAt = $now->modify(sprintf('+%d seconds', $ttl));
        $pages = $this->targets->pages();

        if ($pages === []) {
            throw new RuntimeException('Heat could not find any pages on this site to measure.');
        }

        $timing = $this->settings->samplesPerScenario;
        $phases = [];
        $skipped = [];

        if (($floor = $this->targets->siteActionUrl('users/session-info')) !== null) {
            $floorTiming = max(3, (int) ceil($timing / 2));

            $phases[] = $this->phase(
                Plan::SCENARIO_FLOOR,
                [$floor],
                // session-info answers JSON. Said explicitly, because an action endpoint that is asked
                // for a page and answers with something else is not the cost being priced.
                ['Accept' => 'application/json'],
                warmup: 0,
                timingSamples: $floorTiming,
            );
        }

        $nonce = bin2hex(random_bytes(8));

        $phases[] = $this->phase(Presets::SCENARIO_ANON_UNCACHED, $this->targets->cacheBusted($pages, $nonce));
        $phases[] = $this->phase(Presets::SCENARIO_ANON_CACHED, $pages);

        $account = null;

        try {
            $account = TestUser::create($expiresAt->getTimestamp());
            $session = $this->session($account);

            if ($session !== null) {
                $phases[] = $this->phase(Presets::SCENARIO_USER, $pages, session: $session);
            } else {
                $account->destroy();
                $account = null;
            }
        } catch (Throwable $e) {
            $account?->destroy();
            $account = null;
            $skipped[] = Presets::SCENARIO_USER.' — '.$e->getMessage();
        }

        return new Plan(
            id: Plan::newId(),
            generator: sprintf('Heat %s (Craft %s)', $this->plugin->version, Cms::version()),
            createdAt: $now,
            expiresAt: $expiresAt,
            environment: (string) app()->environment(),
            tokens: [
                Measurement::MODE_TIMING => Probe::mint(Measurement::MODE_TIMING, $ttl),
                Measurement::MODE_COMPOSITION => Probe::mint(Measurement::MODE_COMPOSITION, $ttl),
            ],
            client: [
                'userAgent' => $forBinary ? self::USER_AGENT_BINARY : self::USER_AGENT_PHP,
                // Nothing Heat requests should ever be written into a shared cache as though a
                // visitor had asked for it.
                'headers' => ['Cache-Control' => 'no-store'],
                'timeoutSeconds' => 30,
                'connectTimeoutSeconds' => 10,
                'verifyTls' => $this->settings->verifyTls,
                'followRedirects' => false,
            ],
            limits: [
                'maxRequests' => $this->settings->maxRequests,
                'maxRunSeconds' => $this->settings->maxRunSeconds,
                'abortErrorRate' => $this->settings->abortErrorRate,
                'abortAfterRequests' => Plan::ABORT_AFTER_REQUESTS,
            ],
            phases: $phases,
            account: $account,
            skipped: $skipped,
        );
    }

    /**
     * How the client signs the throwaway account in, the way any visitor's browser would.
     *
     * Craft 6 is a Laravel application, so this is Laravel's CSRF dance rather than Craft 5's: any
     * page in the `web` middleware group starts a session and sets an `XSRF-TOKEN` cookie, and the
     * login action accepts that cookie's value back in an `X-XSRF-TOKEN` header. The health-check
     * action is the cheapest such page, and one no cache in front of the site will answer. The
     * session-info endpoint would hand over a token too, but it deliberately runs without a
     * persisted session, so its token never matches anything.
     *
     * Verified by asking the site who it thinks we are rather than by reading the login response:
     * session-info answers the actual question, and answers it the same way in every version.
     *
     * @return array<string, mixed>|null
     */
    private function session(TestUser $account): ?array
    {
        $csrf = $this->targets->siteActionUrl('app/health-check');
        $login = $this->targets->siteActionUrl('users/login');
        $verify = $this->targets->siteActionUrl('users/session-info');

        if ($csrf === null || $login === null || $verify === null) {
            return null;
        }

        return [
            'csrf' => [
                'url' => $csrf,
                'headers' => ['Accept' => 'text/html'],
                'source' => 'cookie',
                'pointer' => 'XSRF-TOKEN',
            ],
            'login' => [
                'url' => $login,
                'method' => 'POST',
                'headers' => [
                    'Accept' => 'application/json',
                    'X-Requested-With' => 'XMLHttpRequest',
                    'X-XSRF-TOKEN' => '{csrf}',
                ],
                'form' => [
                    'loginName' => $account->username,
                    'password' => $account->password,
                ],
            ],
            'verify' => [
                'url' => $verify,
                'headers' => ['Accept' => 'application/json'],
                'pointer' => '/isGuest',
                'equals' => false,
            ],
        ];
    }

    /**
     * @param  list<string>  $urls
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $session
     * @return array{scenario: string, urls: list<string>, headers: array<string, string>, warmup: int, timingSamples: int, compositionSamples: int, session: array<string, mixed>|null}
     */
    private function phase(
        string $scenario,
        array $urls,
        array $headers = [],
        ?int $warmup = null,
        ?int $timingSamples = null,
        ?array $session = null,
    ): array {
        $timingSamples ??= $this->settings->samplesPerScenario;

        return [
            'scenario' => $scenario,
            'urls' => $urls,
            'headers' => $headers,
            'warmup' => $warmup ?? $this->settings->warmupRequests,
            'timingSamples' => $timingSamples,
            'compositionSamples' => max(1, (int) ceil($timingSamples / 2)),
            'session' => $session,
        ];
    }
}

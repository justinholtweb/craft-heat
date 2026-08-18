<?php

namespace justinholtweb\heat\models;

use craft\base\Model;
use Psr\Log\LogLevel;

/**
 * Plugin-wide settings.
 *
 * Nothing here is marked `required`. A required plugin setting breaks fresh installs outright:
 * `savePluginSettings()` validates the whole model, so one unfilled value blocks saving every
 * *other* setting, and the install is stuck. Validate for correctness when a value is present
 * instead.
 *
 * The machine overrides are the interesting half. Heat probes the box it is running on, and the box
 * it is running on is very often a laptop — so being able to say "model production, which has 64
 * workers and 16 cores" without deploying anything is not a convenience, it is most of the value.
 * Zero means "use what the probe found"; anything else wins, and is recorded as a stated fact
 * rather than an inference, because a human who knows their production config is a better source
 * than any probe.
 */
class Settings extends Model
{
    /** Which preset traffic mix new projections start from. */
    public string $defaultMix = Presets::MIX_BROWSING;

    /** Seconds a visitor spends on a page before clicking again. Zero uses the workload default. */
    public float $thinkTimeSeconds = 0.0;

    /** Concurrent PHP requests the modelled machine allows. Zero probes for it. */
    public int $phpWorkers = 0;

    /** Cores available to the modelled web tier. Zero probes for it. */
    public float $cpuCores = 0.0;

    /** Megabytes of RAM the worker pool may use. Zero probes for it. */
    public float $availableMemoryMb = 0.0;

    /** The modelled database's connection limit. Zero probes for it. */
    public int $dbMaxConnections = 0;

    /** How many queries the modelled database can genuinely run at once. Zero probes for it. */
    public float $dbCores = 0.0;

    /** Seconds before the web server gives up on a request. Zero probes for it. */
    public float $requestTimeoutSeconds = 0.0;

    /**
     * Whether measurement runs may start on a production environment.
     *
     * Off by default, and deliberately awkward to turn on. A measurement pass sends real requests
     * through the real site — modest ones, but real — and the machine best placed to run it is
     * always the one that would suffer most. Staging first.
     */
    public bool $allowProduction = false;

    /**
     * Measured requests per scenario, per mode.
     *
     * More samples narrow the answer and lengthen the pass. A dozen is enough for the trimmed mean
     * to stop moving on a quiet machine; on a laptop with a browser open, more is worth having.
     */
    public int $samplesPerScenario = 12;

    /**
     * Requests made and thrown away before measuring starts.
     *
     * The first request to any page pays for things the second one does not — OPcache compiling the
     * templates, the database filling its buffer pool, Craft warming its own caches. Measuring that
     * would describe a state the site is only in for one visitor.
     */
    public int $warmupRequests = 3;

    /**
     * Whether to verify the TLS certificate when Heat requests its own site.
     *
     * On by default. Local development with a self-signed certificate is the only good reason to
     * turn it off, and a run against production with verification disabled is measuring something
     * it cannot prove is the right server.
     */
    public bool $verifyTls = true;

    /** Most requests a single measurement pass may send, whatever else it is told. */
    public int $maxRequests = 400;

    /** Wall-clock budget for a measurement pass, in seconds. */
    public int $maxRunSeconds = 120;

    /**
     * Error rate at which a measurement pass gives up, 0–1.
     *
     * A run that keeps going after the site starts returning 500s is no longer measuring the site,
     * it is measuring the error page — and it is doing so while making things worse.
     */
    public float $abortErrorRate = 0.25;

    /** How many past runs to keep. Older ones are pruned. */
    public int $keepRuns = 50;

    public string $logLevel = LogLevel::WARNING;

    protected function defineRules(): array
    {
        return [
            [['defaultMix'], 'in', 'range' => array_keys(Presets::mixes())],
            [['thinkTimeSeconds'], 'number', 'min' => 0, 'max' => 3600],
            [['phpWorkers', 'dbMaxConnections'], 'integer', 'min' => 0, 'max' => 100000],
            [['cpuCores', 'dbCores'], 'number', 'min' => 0, 'max' => 4096],
            [['availableMemoryMb'], 'number', 'min' => 0],
            [['requestTimeoutSeconds'], 'number', 'min' => 0, 'max' => 3600],
            // Capped rather than merely validated: these are the numbers that decide how hard Heat
            // is allowed to hit a live site, and a typo in a text field should not be able to turn
            // a diagnostic into an outage.
            [['samplesPerScenario'], 'integer', 'min' => 1, 'max' => 500],
            [['warmupRequests'], 'integer', 'min' => 0, 'max' => 100],
            [['maxRequests'], 'integer', 'min' => 1, 'max' => 20000],
            [['maxRunSeconds'], 'integer', 'min' => 1, 'max' => 3600],
            [['abortErrorRate'], 'number', 'min' => 0, 'max' => 1],
            [['keepRuns'], 'integer', 'min' => 1, 'max' => 1000],
            [['logLevel'], 'in', 'range' => [
                LogLevel::DEBUG,
                LogLevel::INFO,
                LogLevel::NOTICE,
                LogLevel::WARNING,
                LogLevel::ERROR,
                LogLevel::CRITICAL,
                LogLevel::ALERT,
                LogLevel::EMERGENCY,
            ]],
        ];
    }

    /**
     * The machine overrides, with the zeroes — which mean "probe for it" — dropped.
     *
     * @return array<string, int|float>
     */
    public function machineOverrides(): array
    {
        $overrides = [
            'phpWorkers' => $this->phpWorkers,
            'cpuCores' => $this->cpuCores,
            'availableMemoryMb' => $this->availableMemoryMb,
            'dbMaxConnections' => $this->dbMaxConnections,
            'dbCores' => $this->dbCores,
            'requestTimeoutSeconds' => $this->requestTimeoutSeconds,
        ];

        return array_filter($overrides, static fn($value): bool => $value > 0);
    }
}

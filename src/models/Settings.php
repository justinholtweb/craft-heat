<?php

namespace justinholtweb\heat\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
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
    /** Use heat-load if it can be found and run, otherwise the built-in client, and say which. */
    public const LOAD_GENERATOR_AUTO = 'auto';

    /** Use heat-load, and fail the pass rather than quietly falling back if it cannot run. */
    public const LOAD_GENERATOR_BINARY = 'binary';

    /** Use the built-in PHP client. */
    public const LOAD_GENERATOR_PHP = 'php';

    /** The largest pasted SVG icon accepted, in bytes. */
    public const MAX_SVG_BYTES = 20000;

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

    /**
     * Which HTTP client sends the measurement pass's requests.
     *
     * The pass is the same either way — the same pages, the same tokens, the same sequential
     * requests, the same arithmetic afterwards. What changes is who sends them. `heat-load` is a
     * separate binary, and that matters for one reason above the rest: a pass run from a queue job
     * on the web runner occupies one of the very PHP workers it is trying to count, and a binary
     * does not. It also times each request more finely. `auto` uses it when it can be found and
     * falls back to the built-in client when it cannot, and the run says which happened.
     */
    public string $loadGenerator = self::LOAD_GENERATOR_AUTO;

    /**
     * Where the `heat-load` binary is. Accepts an environment variable such as `$HEAT_LOAD_BINARY`.
     *
     * Empty looks in `HEAT_LOAD_BINARY`, then `vendor/bin/heat-load`, then the `PATH`. Only an
     * existing, executable regular file is ever run.
     */
    public ?string $loadGeneratorPath = null;

    /** How many past runs to keep. Older ones are pruned. */
    public int $keepRuns = 50;

    public string $logLevel = LogLevel::WARNING;

    /** The control panel sidebar label. Empty uses “Heat”. */
    public ?string $navLabel = null;

    /** The control panel sidebar icon: a name from Craft’s icon picker, such as `fire`. */
    public ?string $navIcon = null;

    /**
     * Raw SVG for the sidebar icon. Wins over `navIcon`.
     *
     * Stored as entered and sanitised every time it is drawn, rather than once on the way in, so a
     * fix to Craft’s sanitiser protects icons saved before the fix too.
     */
    public ?string $navIconSvg = null;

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
            [['loadGenerator'], 'in', 'range' => [
                self::LOAD_GENERATOR_AUTO,
                self::LOAD_GENERATOR_BINARY,
                self::LOAD_GENERATOR_PHP,
            ]],
            [['loadGeneratorPath'], 'string', 'max' => 1024],
            [['navLabel'], 'string', 'max' => 64],
            [['navIcon'], 'validateNavIcon', 'skipOnEmpty' => true],
            [['navIconSvg'], 'string', 'max' => self::MAX_SVG_BYTES],
            [['navIconSvg'], 'validateNavIconSvg', 'skipOnEmpty' => true],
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

    /**
     * The configured binary path with any environment variable resolved, or null when unset.
     */
    public function resolvedLoadGeneratorPath(): ?string
    {
        $path = trim((string)$this->loadGeneratorPath);

        if ($path === '') {
            return null;
        }

        $resolved = App::parseEnv($path);

        return is_string($resolved) && trim($resolved) !== '' ? trim($resolved) : null;
    }

    public function validateNavIcon(string $attribute): void
    {
        if (!self::iconExists((string)$this->$attribute)) {
            $this->addError($attribute, Craft::t('heat', 'Choose an icon from the icon picker.'));
        }
    }

    public function validateNavIconSvg(string $attribute): void
    {
        if (!self::isSvgMarkup((string)$this->$attribute)) {
            $this->addError($attribute, Craft::t('heat', 'Paste a single <svg> element.'));
        }
    }

    /**
     * Whether a name looks like an icon-picker value: `name`, or `set:name` for a custom icon set.
     *
     * Checked before anything touches the filesystem, so a value such as `../../etc/passwd` never
     * reaches a path.
     */
    public static function isIconName(string $name): bool
    {
        return $name !== ''
            && strlen($name) <= 64
            && preg_match('/^[a-z0-9\-]+(:[a-z0-9\-]+)?$/', $name) === 1;
    }

    /**
     * Whether an icon name is one Craft can draw.
     *
     * A plain name must be one of Craft’s bundled icons — the set the icon picker offers. A
     * `set:name` value from a custom icon set cannot be checked here and is accepted on its shape;
     * Craft draws it or falls back, and either way the nav still renders.
     */
    public static function iconExists(string $name): bool
    {
        if (!self::isIconName($name)) {
            return false;
        }

        if (str_contains($name, ':')) {
            return true;
        }

        // `@appicons` is Craft’s solid set on a real install.
        foreach (["@appicons/$name.svg", "@app/icons/solid/$name.svg", "@app/icons/custom-icons/$name.svg"] as $alias) {
            $path = Craft::getAlias($alias, false);

            if (is_string($path) && is_file($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the text is one `<svg>` element, optionally after an XML declaration, comments or a
     * doctype.
     *
     * Checked before the markup goes anywhere near `Html::svg()`, which would otherwise treat a
     * string that is not SVG as a file path.
     */
    public static function isSvgMarkup(string $svg): bool
    {
        $svg = trim($svg);

        if ($svg === '' || strlen($svg) > self::MAX_SVG_BYTES) {
            return false;
        }

        if (!preg_match('/^(<\?xml[^>]*\?>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg[\s>]/is', $svg)) {
            return false;
        }

        if (!preg_match('/<\/svg>\s*$/i', $svg)) {
            return false;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new \DOMDocument();
        // No network access, no entity expansion.
        $loaded = $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded && $doc->documentElement !== null && strtolower($doc->documentElement->localName) === 'svg';
    }
}

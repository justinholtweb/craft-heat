<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Models;

use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Plugin\PluginSettings;
use CraftCms\Cms\Support\Env;
use DOMDocument;
use JustinHoltWeb\Heat\Data\Presets;
use Override;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Plugin-wide settings.
 *
 * Every Heat 5 key is unchanged, so an upgraded site keeps what it had in project config, and
 * `config/craft/heat.php` overrides them as `config/heat.php` did, as one flat array (no `*`/per-environment blocks).
 *
 * Nothing here is `required`. A required plugin setting breaks fresh installs outright: saving
 * validates the whole model, so one unfilled value blocks saving every *other* setting. Validate
 * for correctness when a value is present instead.
 *
 * The machine overrides are the interesting half. Heat probes the box it is running on, and the box
 * it is running on is very often a laptop — so being able to say "model production, which has 64
 * workers and 16 cores" without deploying anything is not a convenience, it is most of the value.
 * Zero means "use what the probe found"; anything else wins, and is recorded as a stated fact
 * rather than an inference, because a human who knows their production config is a better source
 * than any probe.
 *
 * Text settings are nullable, because Laravel turns a blank field into null before Craft assigns it.
 */
class Settings extends PluginSettings
{
    /** Use `heat-load` when it can run here, otherwise the built-in PHP client. */
    public const string LOAD_GENERATOR_AUTO = 'auto';

    /** Always use `heat-load`, and fail the pass if it cannot run. */
    public const string LOAD_GENERATOR_BINARY = 'binary';

    /** Always use the built-in PHP client. */
    public const string LOAD_GENERATOR_PHP = 'php';

    /** The largest pasted SVG icon accepted, in bytes. */
    public const int MAX_SVG_BYTES = 20000;

    // The model ------------------------------------------------------------------------------

    /** Which preset traffic mix new projections start from. */
    public string $defaultMix = Presets::MIX_BROWSING;

    /** Seconds a visitor spends on a page before clicking again. Zero uses the workload default. */
    public float $thinkTimeSeconds = 0.0;

    // The machine to model ---------------------------------------------------------------------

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

    // The measurement pass ---------------------------------------------------------------------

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
     * Which HTTP client runs the pass: `auto`, `binary` or `php`.
     *
     * `heat-load` is a separate binary, so it does not occupy one of the PHP workers it is
     * counting, and it can run from another machine entirely. `auto` uses it when it is installed
     * and runnable and falls back to the built-in client otherwise, saying so in the run.
     */
    public string $loadGenerator = self::LOAD_GENERATOR_AUTO;

    /**
     * Where `heat-load` is. Empty looks for `$HEAT_LOAD_BINARY`, then `vendor/bin/heat-load`, then
     * `heat-load` on the PATH. `$ENV_VAR` values are resolved.
     */
    public ?string $loadGeneratorPath = null;

    // Housekeeping -----------------------------------------------------------------------------

    /** How many past runs to keep (Pro). Older ones are pruned. */
    public int $keepRuns = 50;

    /** Minimum level for Heat's `heat` log channel. */
    public string $logLevel = 'warning';

    // Control panel ----------------------------------------------------------------------------

    /** The CP sidebar label. Empty uses "Heat". */
    public ?string $navLabel = null;

    /** The CP sidebar icon: an icon name from Craft's icon picker. Empty uses Heat's own. */
    public ?string $navIcon = null;

    /** Raw SVG for the CP sidebar icon. Wins over `navIcon`. Sanitised every time it's drawn. */
    public ?string $navIconSvg = null;

    public function getRules(): array
    {
        return [
            'defaultMix' => ['in:'.implode(',', array_keys(Presets::mixes()))],
            'thinkTimeSeconds' => ['numeric', 'min:0', 'max:3600'],
            'phpWorkers' => ['integer', 'min:0', 'max:100000'],
            'dbMaxConnections' => ['integer', 'min:0', 'max:100000'],
            'cpuCores' => ['numeric', 'min:0', 'max:4096'],
            'dbCores' => ['numeric', 'min:0', 'max:4096'],
            'availableMemoryMb' => ['numeric', 'min:0'],
            'requestTimeoutSeconds' => ['numeric', 'min:0', 'max:3600'],
            'allowProduction' => ['boolean'],
            // Capped rather than merely validated: these are the numbers that decide how hard Heat
            // is allowed to hit a live site, and a typo in a text field should not be able to turn
            // a diagnostic into an outage.
            'samplesPerScenario' => ['integer', 'min:1', 'max:500'],
            'warmupRequests' => ['integer', 'min:0', 'max:100'],
            'verifyTls' => ['boolean'],
            'maxRequests' => ['integer', 'min:1', 'max:20000'],
            'maxRunSeconds' => ['integer', 'min:1', 'max:3600'],
            'abortErrorRate' => ['numeric', 'min:0', 'max:1'],
            'loadGenerator' => ['in:'.implode(',', [self::LOAD_GENERATOR_AUTO, self::LOAD_GENERATOR_BINARY, self::LOAD_GENERATOR_PHP])],
            'loadGeneratorPath' => ['nullable', 'string', 'max:1024'],
            'keepRuns' => ['integer', 'min:1', 'max:1000'],
            'logLevel' => ['in:debug,info,notice,warning,error,critical,alert,emergency'],
            'navLabel' => ['nullable', 'string', 'max:64'],
            'navIcon' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9\-]+(:[a-z0-9\-]+)?$/'],
            'navIconSvg' => ['nullable', 'string', 'max:'.self::MAX_SVG_BYTES],
        ];
    }

    public function getMessages(): array
    {
        return [
            'navIcon.regex' => t('Choose an icon from the icon picker.', category: 'heat'),
        ];
    }

    /**
     * Normalises the text settings, then makes the checks a rule string can't express: the icon must
     * exist and the SVG must be one `<svg>` element.
     */
    #[Override]
    public function validate(array|string|null $attributeNames = null, bool $clearErrors = true, bool $throw = false): bool
    {
        foreach (['navLabel', 'navIcon', 'navIconSvg', 'loadGeneratorPath'] as $attribute) {
            $value = $this->$attribute;
            $this->$attribute = is_string($value) && trim($value) !== '' ? trim($value) : null;
        }

        parent::validate($attributeNames, $clearErrors, $throw);
        $errors = $this->errors();

        if ($this->navIcon !== null && ! $errors->has('navIcon') && ! self::iconExists($this->navIcon)) {
            $errors->add('navIcon', t('Choose an icon from the icon picker.', category: 'heat'));
        }

        if ($this->navIconSvg !== null && ! $errors->has('navIconSvg') && ! self::isSvgMarkup($this->navIconSvg)) {
            $errors->add('navIconSvg', t('Paste a single <svg> element.', category: 'heat'));
        }

        return $errors->isEmpty();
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

        return array_filter($overrides, static fn ($value): bool => $value > 0);
    }

    /** The configured `heat-load` path with any `$ENV_VAR` resolved, or null for "look for it". */
    public function resolvedLoadGeneratorPath(): ?string
    {
        $path = Env::parse($this->loadGeneratorPath);

        return is_string($path) && trim($path) !== '' ? trim($path) : null;
    }

    public static function iconExists(string $icon): bool
    {
        if (str_contains($icon, ':')) {
            // A custom icon set's `set:name`: checked when it's drawn.
            return true;
        }

        try {
            return is_file(Icons::resolveIconPath($icon));
        } catch (Throwable) {
            return false;
        }
    }

    /** Whether the text is one `<svg>` element (optionally after an XML declaration or comments). */
    public static function isSvgMarkup(string $svg): bool
    {
        $svg = trim($svg);

        if ($svg === '' || strlen($svg) > self::MAX_SVG_BYTES) {
            return false;
        }

        if (! preg_match('/^(<\?xml[^>]*\?>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg[\s>]/is', $svg) || ! preg_match('/<\/svg>\s*$/i', $svg)) {
            return false;
        }

        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument;

        try {
            // No network, no entity expansion.
            $loaded = $doc->loadXML($svg, LIBXML_NONET);
        } catch (Throwable) {
            $loaded = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $loaded && $doc->documentElement !== null && strtolower($doc->documentElement->localName) === 'svg';
    }
}

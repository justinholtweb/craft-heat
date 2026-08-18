<?php

namespace justinholtweb\heat\web;

use Craft;

/**
 * The token that turns instrumentation on for one request, and the rules about who may do that.
 *
 * Instrumentation is off for everybody by default and cannot be switched on from outside. It costs
 * a little time, and more importantly it puts query counts, database timings and memory figures in a
 * response header — a small but genuine disclosure about how the site is built, and not something to
 * hand to anyone who thinks to ask.
 *
 * So the header carries a token signed with the installation's own security key, via Craft's
 * `hashData`/`validateData`, which is HMAC-SHA256 and constant-time on the way back. The payload
 * carries an expiry, so a token captured from a run cannot be replayed a week later, and the mode,
 * so a request cannot quietly ask for more instrumentation than the run intended.
 */
final class Probe
{
    /** Request header carrying the signed token. */
    public const HEADER = 'X-Heat-Probe';

    /** Response header carrying the metrics. */
    public const METRICS_HEADER = 'X-Heat-Metrics';

    /** How long a minted token stays valid. Long enough for a run, far too short to be worth stealing. */
    public const TTL_SECONDS = 900;

    /**
     * Mints a token for one measurement mode.
     */
    public static function mint(string $mode, int $ttl = self::TTL_SECONDS): string
    {
        $payload = json_encode([
            'mode' => $mode,
            'exp' => time() + max(1, $ttl),
        ]);

        return Craft::$app->getSecurity()->hashData((string)$payload);
    }

    /**
     * Reads a token back, returning its mode, or null if it is not ours or no longer valid.
     */
    public static function modeFrom(?string $token): ?string
    {
        if ($token === null || $token === '') {
            return null;
        }

        $payload = Craft::$app->getSecurity()->validateData($token);

        if ($payload === false) {
            return null;
        }

        $data = json_decode($payload, true);

        if (!is_array($data) || !isset($data['mode'], $data['exp'])) {
            return null;
        }

        if ((int)$data['exp'] < time()) {
            return null;
        }

        return (string)$data['mode'];
    }
}

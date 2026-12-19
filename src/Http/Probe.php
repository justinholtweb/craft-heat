<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Http;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The token that turns instrumentation on for one request, and the rules about who may do that.
 *
 * Instrumentation is off for everybody by default and cannot be switched on from outside. It costs
 * a little time, and more importantly it puts query counts, database timings and memory figures in a
 * response header — a small but genuine disclosure about how the site is built, and not something to
 * hand to anyone who thinks to ask.
 *
 * So the header carries a token sealed with the application key. Heat 5 signed it with Craft's
 * `hashData()`; Craft 6 has no equivalent, so this uses Laravel's encrypter (`Crypt`), which is
 * AES-256 with an HMAC checked in constant time before anything is decrypted — a token nobody else
 * can mint, and one that reveals nothing when it is copied out of a plan file. The payload carries
 * an expiry, so a token captured from a run cannot be replayed a week later, and the mode, so a
 * request cannot quietly ask for more instrumentation than the run intended.
 */
final class Probe
{
    /** Request header carrying the token. */
    public const string HEADER = 'X-Heat-Probe';

    /** Response header carrying the metrics. */
    public const string METRICS_HEADER = 'X-Heat-Metrics';

    /** How long a minted token stays valid. Long enough for a run, far too short to be worth stealing. */
    public const int TTL_SECONDS = 900;

    /**
     * Mints a token for one measurement mode.
     */
    public static function mint(string $mode, int $ttl = self::TTL_SECONDS): string
    {
        return Crypt::encryptString((string) json_encode([
            'mode' => $mode,
            'exp' => now()->getTimestamp() + max(1, $ttl),
        ]));
    }

    /**
     * Reads a token back, returning its mode, or null if it is not ours or no longer valid.
     */
    public static function modeFrom(?string $token): ?string
    {
        if ($token === null || $token === '') {
            return null;
        }

        try {
            $payload = Crypt::decryptString($token);
        } catch (DecryptException) {
            return null;
        }

        $data = json_decode($payload, true);

        if (! is_array($data) || ! isset($data['mode'], $data['exp'])) {
            return null;
        }

        if ((int) $data['exp'] < now()->getTimestamp()) {
            return null;
        }

        return (string) $data['mode'];
    }
}

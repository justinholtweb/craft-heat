<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Capacity;

/**
 * The Erlang queueing formulas, in the only form that survives real inputs.
 *
 * Heat needs to answer "given c PHP workers and an offered load of a requests-in-service worth of
 * traffic, how long does a request wait before a worker picks it up?" That is the M/M/c queue, and
 * the textbook Erlang-C formula is
 *
 *     C(c, a) = (a^c / c!) / ((1 - a/c) · Σ a^n/n! + a^c / c!)
 *
 * which is useless here: a PHP-FPM pool of 200 workers means computing 200! and a^200, and both
 * overflow a double long before the division cancels them out. Every value Heat is asked about —
 * worker pools, CPU cores, database connections — sits in exactly the range where the naive form
 * breaks.
 *
 * So both formulas are computed through the Erlang-B recurrence instead, which is numerically
 * stable for any c because every step is a ratio of quantities of the same magnitude:
 *
 *     B(0, a) = 1
 *     B(n, a) = a·B(n-1, a) / (n + a·B(n-1, a))
 *
 * and Erlang-C follows from Erlang-B exactly, not approximately:
 *
 *     C(c, a) = B(c, a) / (1 - ρ·(1 - B(c, a))),  ρ = a/c
 *
 * Nothing in this class knows what a "request" is. It takes numbers and returns numbers, which is
 * why it can be tested against published Erlang tables rather than against Heat's own opinions.
 */
final class ErlangC
{
    /**
     * Erlang-B: the probability that a request arriving at a c-server system with no queue finds
     * every server busy and is turned away.
     *
     * Heat does not model blocking directly — this exists because Erlang-C is derived from it.
     *
     * @param  int  $servers  Number of servers (c). Must be at least 1.
     * @param  float  $offeredLoad  Offered load in erlangs (a = arrival rate × service time).
     */
    public static function blocking(int $servers, float $offeredLoad): float
    {
        if ($servers < 1) {
            return 1.0;
        }

        if ($offeredLoad <= 0.0) {
            return 0.0;
        }

        $b = 1.0;

        for ($n = 1; $n <= $servers; $n++) {
            $b = ($offeredLoad * $b) / ($n + $offeredLoad * $b);
        }

        return $b;
    }

    /**
     * Erlang-C: the probability that an arriving request has to wait at all.
     *
     * At or beyond saturation (a >= c) every request eventually waits, so the answer is 1. Callers
     * are expected to clamp the offered load before asking about a saturated system, because the
     * *mean* wait there is infinite and no finite number would be honest.
     *
     * @param  int  $servers  Number of servers (c).
     * @param  float  $offeredLoad  Offered load in erlangs (a).
     */
    public static function waitProbability(int $servers, float $offeredLoad): float
    {
        if ($servers < 1) {
            return 1.0;
        }

        if ($offeredLoad <= 0.0) {
            return 0.0;
        }

        if ($offeredLoad >= $servers) {
            return 1.0;
        }

        $b = self::blocking($servers, $offeredLoad);
        $utilization = $offeredLoad / $servers;

        $denominator = 1.0 - $utilization * (1.0 - $b);

        // Guard against the utilization → 1 limit collapsing the denominator to zero.
        if ($denominator <= 1e-12) {
            return 1.0;
        }

        return min(1.0, $b / $denominator);
    }

    /**
     * Mean time a request spends waiting for a free server, in the same unit as $serviceTime.
     *
     *     W = C(c, a) · S / (c - a)
     *
     * The caller must keep a strictly below c. An unsaturated queue is the only kind with a finite
     * mean wait, and Heat handles saturation at a higher level — by capping throughput at the
     * bottleneck's ceiling and deriving response time from Little's law instead, which stays finite
     * and stays true.
     *
     * @param  int  $servers  Number of servers (c).
     * @param  float  $offeredLoad  Offered load in erlangs (a), which must be < $servers.
     * @param  float  $serviceTime  Mean service time per request (S).
     */
    public static function meanWait(int $servers, float $offeredLoad, float $serviceTime): float
    {
        if ($servers < 1 || $serviceTime <= 0.0) {
            return 0.0;
        }

        if ($offeredLoad <= 0.0) {
            return 0.0;
        }

        $headroom = $servers - $offeredLoad;

        if ($headroom <= 1e-9) {
            return INF;
        }

        return self::waitProbability($servers, $offeredLoad) * $serviceTime / $headroom;
    }
}

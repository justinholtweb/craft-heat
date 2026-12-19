<?php

declare(strict_types=1);

use JustinHoltWeb\Heat\Capacity\ErlangC;

/**
 * Checked against the closed forms rather than against Heat's own output.
 *
 * M/M/1 and M/M/2 have exact expressions that can be written down independently — P(wait) = ρ for a
 * single server, 2ρ²/(1+ρ) for two — so agreeing with them is evidence the recurrence is right, in
 * a way that agreeing with a previously-recorded number would not be.
 */
it('matches the closed form for a single server', function () {
    // M/M/1: the probability of waiting is simply the utilisation.
    foreach ([0.1, 0.25, 0.5, 0.75, 0.9] as $rho) {
        expect(ErlangC::waitProbability(1, $rho))->toBeGreaterThan($rho - 1e-9)
            ->and(ErlangC::waitProbability(1, $rho))->toBeLessThan($rho + 1e-9);
    }
});

it('matches the closed form for two servers', function () {
    foreach ([0.2, 0.5, 0.8] as $rho) {
        $expected = (2 * $rho ** 2) / (1 + $rho);

        expect(ErlangC::waitProbability(2, $rho * 2))->toEqualWithDelta($expected, 1e-9);
    }
});

it('matches a published Erlang C value', function () {
    // a = 1.5 erlangs over 3 servers.
    expect(ErlangC::waitProbability(3, 1.5))->toEqualWithDelta(0.236842, 1e-5);
});

it('gives the M/M/1 mean wait', function () {
    // W = ρS/(1-ρ). With ρ = 0.5 and S = 0.2s, a request waits exactly as long as it runs.
    expect(ErlangC::meanWait(1, 0.5, 0.2))->toEqualWithDelta(0.2, 1e-9);

    // And total response time is S/(1-ρ), the textbook result.
    expect(0.2 + ErlangC::meanWait(1, 0.5, 0.2))->toEqualWithDelta(0.4, 1e-9);
});

it('stays finite where the textbook formula overflows', function () {
    // 200 servers means 200! and a^200 in the naive form — both infinite in a double. This is the
    // case Heat is asked about most: a real FPM pool.
    $probability = ErlangC::waitProbability(200, 180.0);

    expect($probability)->toBeFloat()
        ->and(is_finite($probability))->toBeTrue()
        ->and($probability)->toBeGreaterThan(0.0)
        ->and($probability)->toBeLessThan(1.0);

    expect(ErlangC::waitProbability(2000, 1900.0))->toBeGreaterThan(0.0);
});

it('rises with load and falls with servers', function () {
    expect(ErlangC::waitProbability(10, 5.0))->toBeLessThan(ErlangC::waitProbability(10, 8.0));
    expect(ErlangC::waitProbability(20, 10.0))->toBeLessThan(ErlangC::waitProbability(10, 5.0));
});

it('treats a saturated queue as certain to wait, with an infinite mean', function () {
    expect(ErlangC::waitProbability(4, 4.0))->toBe(1.0);
    expect(ErlangC::meanWait(4, 4.0, 0.1))->toBe(INF);
});

it('returns nothing for no load', function () {
    expect(ErlangC::waitProbability(4, 0.0))->toBe(0.0);
    expect(ErlangC::meanWait(4, 0.0, 0.1))->toBe(0.0);
    expect(ErlangC::blocking(4, 0.0))->toBe(0.0);
});

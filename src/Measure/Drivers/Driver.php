<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure\Drivers;

use JustinHoltWeb\Heat\Measure\Plan;

/**
 * Something that can send a measurement pass's requests: the built-in PHP client, or `heat-load`.
 *
 * A driver executes a {@see Plan} and reports what happened as the protocol's events, one call to
 * `$emit` per event, in order. It decides nothing.
 */
interface Driver
{
    /** What the run records as its `client`: `php`, or `heat-load 1.0.0`. */
    public function name(): string;

    /**
     * @param  callable(array<string, mixed>): void  $emit
     */
    public function run(Plan $plan, callable $emit): void;
}

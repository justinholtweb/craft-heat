<?php

namespace justinholtweb\heat\measure\drivers;

use justinholtweb\heat\measure\Plan;

/**
 * Something that can execute a measurement plan: send its requests, one at a time, and report
 * each as an event.
 *
 * A driver decides nothing. The pages, the order, the counts, the tokens and the account are all
 * in the {@see Plan}; a driver's job is to send them and say what came back, as the events
 * described in `loadgen/PROTOCOL.md`. Everything that turns those events into costs happens in
 * {@see \justinholtweb\heat\measure\PassLog}, once, for both drivers.
 */
interface Driver
{
    /** What to record as the run's `client`, once the run has said who it is. */
    public function name(): string;

    /**
     * Runs the plan, calling `$emit` with each event in order.
     *
     * @param callable(array<string, mixed>): void $emit
     */
    public function run(Plan $plan, callable $emit): void;
}

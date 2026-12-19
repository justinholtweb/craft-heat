<?php

namespace justinholtweb\heat\measure\drivers;

/**
 * `heat-load` could not be started, or exited before running any of the plan.
 *
 * Kept apart from failures that happen once it is running, because the two call for different
 * responses: with the `auto` setting, a binary that never started is a reason to fall back to the
 * built-in client, while one that started and then failed has already sent requests and been
 * counted, and running the plan again would count them twice.
 */
final class HeatLoadUnavailable extends \RuntimeException
{
}

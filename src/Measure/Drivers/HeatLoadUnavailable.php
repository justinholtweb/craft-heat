<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure\Drivers;

use RuntimeException;

/**
 * `heat-load` could not run the pass at all — it could not be started, or exited before its `start`
 * line. With the load generator on `auto` the pass falls back to the PHP client and says why; on
 * `binary` it fails.
 */
final class HeatLoadUnavailable extends RuntimeException {}

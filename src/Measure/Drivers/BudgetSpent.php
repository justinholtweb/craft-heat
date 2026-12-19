<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Measure\Drivers;

use RuntimeException;

/** Thrown inside the PHP client once a limit is reached, after its `stop` event has gone out. */
final class BudgetSpent extends RuntimeException {}

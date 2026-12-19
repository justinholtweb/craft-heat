<?php

namespace justinholtweb\heat\measure\drivers;

/**
 * Thrown inside {@see PhpDriver} to unwind out of the phase loops once a limit is reached.
 *
 * @internal
 */
final class BudgetSpent extends \RuntimeException
{
}

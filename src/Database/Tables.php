<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Database;

/**
 * Heat's table names, unprefixed: Laravel adds the connection's prefix itself.
 *
 * Here rather than on the install migration, which Craft `require`s outside the autoloader. The
 * names are Heat 5's (`{{%heat_runs}}`, `{{%heat_costs}}`), so an upgraded site keeps its runs and
 * its measured costs.
 */
final class Tables
{
    public const string RUNS = 'heat_runs';

    public const string COSTS = 'heat_costs';
}

<?php

declare(strict_types=1);

/**
 * Test bootstrap.
 *
 * The suite runs without booting Craft. Heat's load-bearing code — the capacity model, the
 * Erlang-C solver, the workload arithmetic, the cost models — is plain PHP over plain numbers by
 * design: a prediction engine that needs a database to answer "how many requests per second can
 * this machine serve" would be untestable at exactly the point where being wrong is expensive.
 *
 * The parts that genuinely need a machine (the probes, which read FPM pool files, cgroup limits
 * and MySQL variables) are exercised against the plugin-testing harness instead. Faking a
 * /proc filesystem well enough to prove anything costs more than it proves.
 */

require_once __DIR__ . '/../vendor/autoload.php';

// Yii2 is not autoloadable on its own — Yii.php registers the class map, the DI container and the
// `Yii` alias. Craft normally does this during bootstrap; the models extend craft\base\Model, so
// their validators need it.
require_once __DIR__ . '/../vendor/yiisoft/yii2/Yii.php';

// The same for `Craft`, which is not in Composer's class map either. With no application, its
// `t()` falls back to Yii's placeholder substitution, which is all a validation message needs.
require_once __DIR__ . '/../vendor/craftcms/cms/src/Craft.php';

ini_set('date.timezone', 'UTC');
date_default_timezone_set('UTC');

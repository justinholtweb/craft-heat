<?php

namespace justinholtweb\heat\web;

use Craft;
use craft\web\Application;
use justinholtweb\heat\measure\Meter;
use justinholtweb\heat\models\Measurement;
use yii\base\Event;

/**
 * Measures a request from inside it, and hands the numbers back in a response header.
 *
 * This is the half of Heat that makes the other half worth anything. A load generator outside the
 * site can time a response; only something running *inside* the request can say that the 340ms was
 * 90ms of CPU, 180ms in the database across 131 queries, and 60ms blocked on something else — and
 * that decomposition is what turns "it got slow" into "you run out of workers, not cores".
 *
 * Two things it has to get right, neither obvious:
 *
 * **It must not change what it measures.** Yii's query profiler renders the raw SQL of every
 * statement to use as a profiling label, which on a two-hundred-query page is real work charged to
 * the request. So profiling is only enabled in composition mode; timing mode leaves it alone, and
 * {@see \justinholtweb\heat\measure\Aggregate} combines the two passes afterwards. Database timings
 * are taken around execution itself, so they compose across modes without reconciliation.
 *
 * **The measurement starts late.** Craft has autoloaded, read its config and applied project config
 * before any plugin's `init()` runs. That prelude is charged to CPU in full, which it very nearly
 * is — parsing and autoloading, with no waiting in it — and quietly omitting it would understate
 * every request by the same amount.
 */
final class Instrumentation
{
    private static bool $registered = false;

    /**
     * Starts measuring, if this request asked to be measured and carries a valid token.
     *
     * Called from the plugin's `init()`: as early as a plugin can act, and early enough that the
     * expensive part of any request — routing, element queries, rendering — is still ahead.
     */
    public static function register(): void
    {
        if (self::$registered || !Craft::$app instanceof Application) {
            return;
        }

        $mode = Probe::modeFrom(Craft::$app->getRequest()->getHeaders()->get(Probe::HEADER));

        if ($mode === null) {
            return;
        }

        self::$registered = true;

        $prelude = defined('YII_BEGIN_TIME')
            ? max(0.0, (microtime(true) - YII_BEGIN_TIME) * 1000)
            : 0.0;

        $meter = new Meter($prelude);

        if ($mode === Measurement::MODE_COMPOSITION) {
            $meter->profileDatabase();
        }

        // Fires after the response has been prepared and before it is sent, which is the last moment
        // a header can still be added.
        Event::on(Application::class, Application::EVENT_AFTER_REQUEST, static function() use ($meter, $mode) {
            $response = Craft::$app->getResponse();

            if ($response->isSent) {
                return;
            }

            $payload = json_encode(['mode' => $mode] + $meter->read());

            if ($payload !== false) {
                $response->getHeaders()->set(Probe::METRICS_HEADER, base64_encode($payload));
            }
        });
    }
}

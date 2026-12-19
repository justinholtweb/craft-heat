<?php

declare(strict_types=1);

namespace JustinHoltWeb\Heat\Database\Migrations;

use CraftCms\Cms\Database\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use JustinHoltWeb\Heat\Database\Tables;

/**
 * Heat's two tables, exactly as Heat 5 left them: its install migration plus
 * `m260817_120000_add_costs_table`, folded together.
 *
 * Everything interesting in a run is a JSON payload, and that is deliberate rather than a shortcut:
 * a run is a record of what Heat believed at a moment — the probed machine, the measured costs, the
 * assumptions in force, the projection they produced — and the point of keeping it is being able to
 * look at an old one and see why it said what it said. Normalising that into columns would mean a
 * schema migration every time the model learns to consider something new, and would quietly
 * rewrite history each time. The columns that do exist are only the ones worth sorting a list by.
 *
 * A site upgrading from Craft 5 already has both tables (`$minVersionRequired` guarantees it), so
 * each is skipped when it exists and its rows carry over untouched.
 */
class Install extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable(Tables::RUNS)) {
            Schema::create(Tables::RUNS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->string('label')->default('');
                // The preset traffic mix this run projected — the answer means nothing without it.
                $table->string('mix', 64)->default('');
                // Which environment produced it. A run from a laptop and a run from production are
                // not comparable, and the list has to be able to say so at a glance.
                $table->string('environment', 64)->default('');
                // Whether the costs behind it were measured or assumed. The single most important
                // thing to know about a projection before quoting it at anyone.
                $table->boolean('measured')->default(false);
                $table->double('maxThroughput')->nullable();
                $table->integer('comfortableUsers')->nullable();
                $table->integer('breakingUsers')->nullable();
                $table->string('bottleneck', 64)->default('');
                $table->longText('payload')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->index('dateCreated');
            });
        }

        // The latest measured cost per scenario. Deliberately not a history: a cost is only
        // meaningful next to the machine and the code it was taken on, and that pairing lives in
        // a run. This table answers the narrower question of what the next projection should use
        // instead of an estimate.
        if (! Schema::hasTable(Tables::COSTS)) {
            Schema::create(Tables::COSTS, function (Blueprint $table) {
                $table->integer('id', true);
                $table->string('scenario', 64);
                // Measurements from a laptop and a projection configured for production are each
                // reasonable and together meaningless.
                $table->string('environment', 64)->default('');
                $table->text('payload')->nullable();
                $table->text('spread')->nullable();
                $table->dateTime('dateCreated');
                $table->dateTime('dateUpdated');
                $table->char('uid', 36)->default('0');

                $table->unique('scenario');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists(Tables::COSTS);
        Schema::dropIfExists(Tables::RUNS);
    }
}

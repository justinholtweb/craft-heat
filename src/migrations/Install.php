<?php

namespace justinholtweb\heat\migrations;

use craft\db\Migration;

/**
 * Installs Heat's run history.
 *
 * One table, and everything interesting in it is a JSON payload. That is a deliberate choice rather
 * than a shortcut: a run is a *record of what Heat believed at a moment* — the probed machine, the
 * measured costs, the assumptions in force, the projection they produced — and the whole point of
 * keeping it is being able to look at an old one and see why it said what it said. Normalising that
 * into columns would mean a schema migration every time the model learns to consider something new,
 * and would quietly rewrite history each time, since old runs would come back through the new
 * columns rather than the ones they were made with.
 *
 * The columns that do exist are only the ones worth querying or sorting a list by.
 */
class Install extends Migration
{
    public const TABLE_RUNS = '{{%heat_runs}}';
    public const TABLE_COSTS = '{{%heat_costs}}';

    public function safeUp(): bool
    {
        $this->createRunsTable();
        $this->createCostsTable();

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::TABLE_COSTS);
        $this->dropTableIfExists(self::TABLE_RUNS);

        return true;
    }

    private function createRunsTable(): void
    {
        if ($this->db->tableExists(self::TABLE_RUNS)) {
            return;
        }

        $this->createTable(self::TABLE_RUNS, [
            'id' => $this->primaryKey(),
            'label' => $this->string()->notNull()->defaultValue(''),
            // The preset traffic mix this run projected — the answer means nothing without it.
            'mix' => $this->string(64)->notNull()->defaultValue(''),
            // Which environment produced it. A run from a laptop and a run from production are not
            // comparable, and the list has to be able to say so at a glance.
            'environment' => $this->string(64)->notNull()->defaultValue(''),
            // Whether the costs behind it were measured or assumed. The single most important thing
            // to know about a projection before quoting it at anyone.
            'measured' => $this->boolean()->notNull()->defaultValue(false),
            'maxThroughput' => $this->double(),
            'comfortableUsers' => $this->integer(),
            'breakingUsers' => $this->integer(),
            'bottleneck' => $this->string(64)->notNull()->defaultValue(''),
            'payload' => $this->longText(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, self::TABLE_RUNS, ['dateCreated']);
    }

    /**
     * The latest measured cost per scenario.
     *
     * Deliberately not a history. A cost is only meaningful next to the machine and the code it was
     * taken on, and that pairing lives in a run; this table exists to answer the narrower question
     * of what the next projection should use instead of an estimate.
     */
    private function createCostsTable(): void
    {
        if ($this->db->tableExists(self::TABLE_COSTS)) {
            return;
        }

        $this->createTable(self::TABLE_COSTS, [
            'id' => $this->primaryKey(),
            'scenario' => $this->string(64)->notNull(),
            // Which environment produced it. Measurements from a laptop and a projection configured
            // for production are each reasonable and together meaningless.
            'environment' => $this->string(64)->notNull()->defaultValue(''),
            'payload' => $this->text(),
            'spread' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, self::TABLE_COSTS, ['scenario'], true);
    }
}

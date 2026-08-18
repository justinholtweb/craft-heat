<?php

namespace justinholtweb\heat\migrations;

use craft\db\Migration;

/**
 * Adds the measured-cost store to installations made before the measurement pass existed.
 */
class m260817_120000_add_costs_table extends Migration
{
    public function safeUp(): bool
    {
        if ($this->db->tableExists(Install::TABLE_COSTS)) {
            return true;
        }

        $this->createTable(Install::TABLE_COSTS, [
            'id' => $this->primaryKey(),
            'scenario' => $this->string(64)->notNull(),
            'environment' => $this->string(64)->notNull()->defaultValue(''),
            'payload' => $this->text(),
            'spread' => $this->text(),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
        ]);

        $this->createIndex(null, Install::TABLE_COSTS, ['scenario'], true);

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(Install::TABLE_COSTS);

        return true;
    }
}

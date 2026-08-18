<?php

namespace justinholtweb\heat\records;

use craft\db\ActiveRecord;
use justinholtweb\heat\migrations\Install;

/**
 * The latest measured cost of one scenario.
 *
 * @property int $id
 * @property string $scenario
 * @property string $environment
 * @property string|null $payload
 * @property string|null $spread
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 */
class CostRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Install::TABLE_COSTS;
    }
}

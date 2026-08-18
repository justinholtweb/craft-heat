<?php

namespace justinholtweb\heat\records;

use craft\db\ActiveRecord;
use justinholtweb\heat\migrations\Install;

/**
 * A stored run.
 *
 * @property int $id
 * @property string $label
 * @property string $mix
 * @property string $environment
 * @property bool $measured
 * @property float|null $maxThroughput
 * @property int|null $comfortableUsers
 * @property int|null $breakingUsers
 * @property string $bottleneck
 * @property string|null $payload
 * @property string $dateCreated
 * @property string $dateUpdated
 * @property string $uid
 */
class RunRecord extends ActiveRecord
{
    public static function tableName(): string
    {
        return Install::TABLE_RUNS;
    }
}

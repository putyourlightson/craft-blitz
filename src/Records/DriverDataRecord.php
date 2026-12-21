<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Records;

use craft\db\ActiveRecord;

/**
 * @property int $id
 * @property string $driver
 * @property string|array $data
 */
class DriverDataRecord extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function tableName(): string
    {
        return '{{%blitz_driverdata}}';
    }
}

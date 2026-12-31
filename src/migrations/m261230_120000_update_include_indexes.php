<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\migrations;

use craft\db\Migration;
use putyourlightson\blitz\records\IncludeRecord;

class m261230_120000_update_include_indexes extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $table = IncludeRecord::tableName();

        // Legacy records don’t identify which includes can be cached.
        $this->delete($table);
        $this->alterColumn($table, 'index', $this->char(65)->notNull());

        return true;
    }
}

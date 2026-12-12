<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace putyourlightson\blitz\migrations;

use craft\db\Migration;
use putyourlightson\blitz\records\ElementQueryCacheRecord;

class m261211_120000_add_elementquerycache_queryid_index extends Migration
{
    /**
     * @inheritdoc
     */
    public function safeUp(): bool
    {
        $this->createIndexIfMissing(ElementQueryCacheRecord::tableName(), 'queryId');

        return true;
    }
}

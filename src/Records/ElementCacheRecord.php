<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Records;

use craft\db\ActiveQuery;
use craft\db\ActiveRecord;
use craft\records\Element;
use craft\records\Element_SiteSettings;

/**
 * @property int $cacheId
 * @property int $elementId
 * @property int $siteId
 * @property-read CacheRecord $cache
 */
class ElementCacheRecord extends ActiveRecord
{
    /**
     * @inheritdoc
     */
    public static function tableName(): string
    {
        return '{{%blitz_elementcaches}}';
    }

    /**
     * Returns the associated cache
     */
    public function getCache(): ActiveQuery
    {
        return $this->hasOne(CacheRecord::class, ['id' => 'cacheId']);
    }

    /**
     * Returns the associated element
     */
    public function getElement(): ActiveQuery
    {
        return $this->hasOne(Element::class, ['id' => 'elementId']);
    }

    /**
     * Returns the associated element site
     */
    public function getElementSite(): ActiveQuery
    {
        return $this->hasOne(Element_SiteSettings::class, ['elementId' => 'elementId']);
    }
}

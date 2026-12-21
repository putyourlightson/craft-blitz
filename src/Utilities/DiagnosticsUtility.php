<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Utilities;

use Craft;
use craft\base\Utility;
use PutYourLightsOn\Blitz\Assets\BlitzAsset;
use PutYourLightsOn\Blitz\Helpers\DiagnosticsHelper;

/**
 * @since 4.10.0
 */
class DiagnosticsUtility extends Utility
{
    /**
     * @inheritdoc
     */
    public static function displayName(): string
    {
        return Craft::t('blitz', 'Blitz Diagnostics');
    }

    /**
     * @inheritdoc
     */
    public static function id(): string
    {
        return 'blitz-diagnostics';
    }

    /**
     * @inheritdoc
     */
    public static function icon(): ?string
    {
        return Craft::getAlias('@putyourlightson/blitz/../resources/icons/diagnostics.svg');
    }

    /**
     * @inheritdoc
     */
    public static function contentHtml(): string
    {
        Craft::$app->getView()->registerAssetBundle(BlitzAsset::class);

        return Craft::$app->getView()->renderTemplate('blitz/_utilities/diagnostics/', [
            'siteId' => DiagnosticsHelper::getSiteId(),
        ]);
    }
}

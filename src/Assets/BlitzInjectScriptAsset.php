<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Assets;

use craft\web\AssetBundle;

class BlitzInjectScriptAsset extends AssetBundle
{
    /**
     * @inheritdoc
     */
    public function init(): void
    {
        $this->sourcePath = '@putyourlightson/blitz/../resources';

        $this->js = [
            'js/blitzInjectScript.js',
        ];

        parent::init();
    }
}

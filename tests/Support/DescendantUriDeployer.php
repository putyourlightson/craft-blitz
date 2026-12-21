<?php

namespace PutYourLightsOn\Blitz\Tests\Support;

use craft\helpers\FileHelper;
use PutYourLightsOn\Blitz\Blitz;
use PutYourLightsOn\Blitz\Drivers\Deployers\BaseDeployer;
use PutYourLightsOn\Blitz\Models\SiteUriModel;

class DescendantUriDeployer extends BaseDeployer
{
    public string $folder;

    public function deployUrisWithProgress(array $siteUris, callable $setProgressHandler = null): void
    {
        foreach ($siteUris as $siteUri) {
            $siteUri = is_array($siteUri) ? new SiteUriModel($siteUri) : $siteUri;
            $path = $this->folder . '/' . $siteUri->siteId . '/' . $siteUri->uri . '/index.html';
            $output = Blitz::$plugin->cacheStorage->get($siteUri);
            if ($output !== null) {
                FileHelper::writeToFile($path, $output);
            } elseif (is_file($path)) {
                unlink($path);
            }
        }
    }
}

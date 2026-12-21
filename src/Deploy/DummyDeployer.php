<?php

namespace PutYourLightsOn\Blitz\Deploy;

class DummyDeployer implements Deployer
{
    public function deployUris(array $siteUris, bool $delete = false): void
    {
    }
}

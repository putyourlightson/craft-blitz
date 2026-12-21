<?php

namespace PutYourLightsOn\Blitz\Generate;

interface CacheGenerator
{
    /**
     * @param list<string> $urls
     * @param callable(int, int): void $progress
     */
    public function generate(array $urls, callable $progress): void;
}

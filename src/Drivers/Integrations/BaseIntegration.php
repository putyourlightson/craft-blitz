<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Drivers\Integrations;

abstract class BaseIntegration implements IntegrationInterface
{
    /**
     * @inheritdoc
     */
    public static function getRequiredPlugins(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public static function getRequiredModules(): array
    {
        return [];
    }

    /**
     * @inheritdoc
     */
    public static function registerEvents(): void
    {
    }
}

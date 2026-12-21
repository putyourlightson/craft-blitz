<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http\Middleware;

use Closure;
use CraftCms\Cms\Http\Controllers\PluginsController;
use CraftCms\Cms\Http\Controllers\PluginStore\PluginStoreController;
use CraftCms\Cms\Support\Url;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RedirectToWelcome
{
    public const string SESSION_KEY = 'blitz.welcomePending';

    public static function url(): string
    {
        return Url::cpUrl('settings/plugins/blitz', ['welcome' => 1]);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && !$request->expectsJson()
            && in_array($request->route()?->getActionName(), [PluginStoreController::class . '@index', PluginsController::class . '@index'], true)
            && $request->hasSession() && $request->session()->pull(self::SESSION_KEY)
        ) {
            return redirect(self::url());
        }

        return $next($request);
    }
}

<?php

use Illuminate\Support\Facades\Route;
use PutYourLightsOn\Blitz\Http\Controllers\IncludeController;
use PutYourLightsOn\Blitz\Storage\Includes;

Route::get(Includes::CACHED_PREFIX . '{index}', IncludeController::class)
    ->whereNumber('index')->withLazySession()->name('blitz.include.cached');
Route::get(Includes::DYNAMIC_PREFIX . '{index}', IncludeController::class)
    ->whereNumber('index')->withLazySession()->name('blitz.include.dynamic');

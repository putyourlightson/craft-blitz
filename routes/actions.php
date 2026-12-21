<?php

use Illuminate\Support\Facades\Route;
use PutYourLightsOn\Blitz\Http\Controllers\CsrfController;
use PutYourLightsOn\Blitz\Http\Controllers\IncludeController;

Route::get('csrf/{format}', CsrfController::class)->whereIn('format', ['json', 'input', 'param', 'token']);
Route::get('include/cached/{index}', IncludeController::class)->whereNumber('index');
Route::get('include/dynamic/{index}', IncludeController::class)->whereNumber('index');

Route::match(['GET', 'POST'], 'cache/{operation}', \PutYourLightsOn\Blitz\Http\Controllers\CacheController::class)
    ->whereIn('operation', \PutYourLightsOn\Blitz\Http\Controllers\CacheController::OPERATIONS);

<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use PutYourLightsOn\Blitz\Http\GenerationRequest;

require getcwd() . '/vendor/autoload.php';

[$url, $token] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
$request = Request::create($url, server: ['HTTP_X_BLITZ_GENERATE' => $token]);
$app = require getcwd() . '/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);

exit($response->isServerError() ? 1 : 0);

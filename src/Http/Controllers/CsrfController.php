<?php

namespace PutYourLightsOn\Blitz\Http\Controllers;

use CraftCms\Cms\Http\ResponseHeaders;
use CraftCms\Cms\Support\Html;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CsrfController
{
    public function __invoke(Request $request, string $format): Response
    {
        $data = [
            'input' => Html::csrfInput(),
            'param' => '_token',
            'token' => $request->session()->token(),
        ];

        return ResponseHeaders::preventCaching($format === 'json' ? response()->json($data) : response($data[$format]));
    }
}

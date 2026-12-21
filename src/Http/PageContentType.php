<?php

namespace PutYourLightsOn\Blitz\Http;

use Symfony\Component\Mime\MimeTypes;

class PageContentType
{
    public static function forUri(string $uri): string
    {
        $extension = pathinfo(parse_url($uri, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION);
        $mime = MimeTypes::getDefault()->getMimeTypes($extension)[0] ?? 'text/html';

        return $mime === 'text/html' ? 'text/html; charset=UTF-8' : $mime;
    }
}

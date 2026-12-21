<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Http;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

class GenerationRequest
{
    public const string HEADER = 'X-Blitz-Generate';

    public static function token(string $url): string
    {
        $url = Request::create($url)->fullUrl();

        return Crypt::encryptString(json_encode([$url, now()->addMinutes(5)->timestamp], JSON_THROW_ON_ERROR));
    }

    public static function matches(Request $request): bool
    {
        $header = $request->header(self::HEADER);
        if ($header === null) {
            return false;
        }

        try {
            $data = json_decode(Crypt::decryptString($header), true);
        } catch (DecryptException) {
            return false;
        }

        return is_array($data)
            && count($data) === 2
            && $data[0] === $request->fullUrl()
            && $data[1] >= now()->timestamp;
    }
}

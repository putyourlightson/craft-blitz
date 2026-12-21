<?php
/**
 * @copyright Copyright (c) PutYourLightsOn
 */

namespace PutYourLightsOn\Blitz\Tests\Native;

use CraftCms\Cms\Support\Env;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PutYourLightsOn\Blitz\Generate\HttpGenerator;
use PutYourLightsOn\Blitz\Http\GenerationRequest;
use RuntimeException;

require_once __DIR__ . '/CraftTestCase.php';

class HttpGeneratorTest extends CraftTestCase
{
    public function testGeneratorResolvesCredentialsAndSendsThemOnlyWhenEnabled(): void
    {
        $url = 'https://blitz-tests.example.test/basic-auth';
        $env = Env::getRepository();
        $env->set('BLITZ_TEST_GENERATOR_PASSWORD', 'fixture:password');
        Http::preventStrayRequests();
        Http::fake([$url => Http::sequence()->push('Protected page')->push('Public page')]);
        try {
            (new HttpGenerator(useBasicAuth: true, username: 'fixture', password: '$BLITZ_TEST_GENERATOR_PASSWORD'))
                ->generate([$url], fn(int $completed, int $total) => self::assertSame([1, 1], [$completed, $total]));
            (new HttpGenerator(username: 'fixture', password: '$BLITZ_TEST_GENERATOR_PASSWORD'))
                ->generate([$url], fn() => null);
        } finally {
            $env->clear('BLITZ_TEST_GENERATOR_PASSWORD');
        }

        Http::assertSentInOrder([
            fn(Request $request) => $request->hasHeader('Authorization', 'Basic ' . base64_encode('fixture:fixture:password'))
                && $request->hasHeader(GenerationRequest::HEADER),
            fn(Request $request) => !$request->hasHeader('Authorization') && $request->hasHeader(GenerationRequest::HEADER),
        ]);
    }

    public function testRejectedBasicAuthenticationFailsGeneration(): void
    {
        $url = 'https://blitz-tests.example.test/basic-auth';
        Http::preventStrayRequests();
        Http::fake([$url => Http::response('', 401)]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The site rejected an authenticated request from the Blitz HTTP generator.');
        (new HttpGenerator(useBasicAuth: true, username: 'fixture', password: 'fixture-password'))
            ->generate([$url], fn() => self::fail('A rejected request should not advance progress.'));
    }
}

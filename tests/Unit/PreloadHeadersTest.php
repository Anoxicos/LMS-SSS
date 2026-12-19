<?php

use App\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

uses(Tests\TestCase::class);

test('preload headers support file and normal responses', function () {
    Vite::shouldReceive('preloadedAssets')->times(4)->andReturn(['/build/app.js' => ['rel=modulepreload']]);
    foreach ([new Response('ok'), new BinaryFileResponse(__FILE__)] as $response) {
        $result = (new AddLinkHeadersForPreloadedAssets())->handle(Request::create('/'), fn () => $response);
        expect($result)->toBe($response);
        expect($result->headers->get('Link'))->toBe('</build/app.js>; rel=modulepreload');

    }
});

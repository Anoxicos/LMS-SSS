<?php

namespace App\Http\Middleware;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Vite;

class AddLinkHeadersForPreloadedAssets
{
    public function handle($request, $next)
    {
        $response = $next($request);
        if (Vite::preloadedAssets() !== []) {
            $response->headers->set('Link', Collection::make(Vite::preloadedAssets())->map(fn ($attributes, $url) => '<'.$url.'>; '.implode('; ', $attributes))->join(', '));

        }
        return $response;

    }
}

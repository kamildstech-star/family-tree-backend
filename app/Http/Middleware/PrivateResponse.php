<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PrivateResponse
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->attributes->has('correlation_id')) {
            $request->attributes->set('correlation_id', (string) Str::uuid());
        }
        $response = $next($request);
        $response->headers->set('X-Request-ID', $request->attributes->get('correlation_id'));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Frame-Options', 'DENY');

        return $response;
    }
}

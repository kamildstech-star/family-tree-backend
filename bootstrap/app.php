<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PrivateResponse;
use App\Http\Middleware\RequireFamilyAccess;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [PrivateResponse::class, HandleInertiaRequests::class]);
        $middleware->alias(['family.active' => RequireFamilyAccess::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $reference = static function (Request $request): string {
            if (! $request->attributes->has('correlation_id')) {
                $request->attributes->set('correlation_id', (string) Str::uuid());
            }

            return $request->attributes->get('correlation_id');
        };
        $exceptions->report(function (Throwable $exception) use ($reference) {
            if (app()->isProduction() && ! app()->runningInConsole()) {
                Log::error('Family Tree request failed.', ['kind' => $exception::class, 'correlation_id' => $reference(request())]);

                return false;
            }

            return null;
        });
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) use ($reference) {
            if ($response->getStatusCode() < 500 || config('app.debug')) {
                return $response;
            }
            $id = $reference($request);
            $headers = ['Cache-Control' => 'private, no-store', 'X-Request-ID' => $id, 'X-Content-Type-Options' => 'nosniff', 'X-Frame-Options' => 'DENY'];
            $status = $response->getStatusCode();

            return $request->expectsJson()
                ? response()->json(['message' => 'We could not complete that request. Try again or share the reference with your administrator.', 'reference' => $id], $status, $headers)
                : response()->view('errors.family-server', ['reference' => $id], $status, $headers);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );
    })->create();

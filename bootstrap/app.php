<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\KeepPrivatePagesOutOfSearch;
use App\Http\Middleware\SetLocale;
use App\Support\Share\ShareError;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/share/v1',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
        // Release downloads, without the web group's session and cookies; and the desktop app's API.
        then: function () {
            Route::group([], base_path('routes/files.php'));
            Route::middleware('api')->prefix('api/app/v1')->group(base_path('routes/desktop-api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Coolify's proxy terminates TLS; trust it so URLs are generated as https.
        $middleware->trustProxies(at: '*');

        // GitHub signs its webhook instead, and a mail client's one-click unsubscribe is a signed link.
        $middleware->validateCsrfTokens(except: ['github/webhook', 'digest/unsubscribe/*']);

        $middleware->web(append: [
            SetLocale::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            KeepPrivatePagesOutOfSearch::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // The share host's API answers every error as { "error", "message" } (rule 16).
        $exceptions->render(fn (ShareError $error) => response()->json($error->toArray(), $error->status));
        $exceptions->render(fn (AuthenticationException $error, Request $request) => $request->is('api/share/*', 'api/app/*')
            ? response()->json(['error' => 'unauthorized', 'message' => 'Sign in first: the token is missing or has expired.'], 401)
            : null);
        $exceptions->render(fn (ValidationException $error, Request $request) => $request->is('api/share/*', 'api/app/*')
            ? response()->json(['error' => 'invalid_request', 'message' => $error->getMessage(), 'errors' => $error->errors()], 422)
            : null);
        $exceptions->render(fn (ThrottleRequestsException $error, Request $request) => $request->is('api/share/*', 'api/app/*')
            ? response()->json([
                'error' => 'rate_limited',
                'message' => 'Too many requests. Try again later.',
                'retry_after' => (int) ($error->getHeaders()['Retry-After'] ?? 60),
            ], 429, $error->getHeaders())
            : null);

        // Every other error of the APIs gets a code too, such as not_found, beside its message.
        $apiError = function (int $status, string $message, array $headers = []) {
            $code = match ($status) {
                403 => 'forbidden',
                404 => 'not_found',
                405 => 'method_not_allowed',
                default => $status >= 500 ? 'server_error' : 'invalid_request',
            };

            return response()->json(['error' => $code, 'message' => $message !== '' ? $message : (SymfonyResponse::$statusTexts[$status] ?? 'Error').'.'], $status, $headers);
        };
        $exceptions->render(fn (ModelNotFoundException $error, Request $request) => $request->is('api/share/*', 'api/app/*')
            ? $apiError(404, 'Not found.')
            : null);
        $exceptions->render(fn (HttpExceptionInterface $error, Request $request) => $request->is('api/share/*', 'api/app/*')
            ? $apiError($error->getStatusCode(), $error->getMessage(), $error->getHeaders())
            : null);
    })->create();

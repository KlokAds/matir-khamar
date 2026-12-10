<?php

use App\Http\Middleware\BookOfflineFormOnce;
use App\Http\Middleware\EnsureAccountIsSecure;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RunWebCron;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        // Notification buttons post from the service worker with a signed link instead of a form token.
        // Klok's hub answers the assistant chat server to server, signed with this app's key.
        $middleware->validateCsrfTokens(except: ['reminders/*/act/*', 'push/received', 'agent/callback', 'agent/problem']);

        // Every request (pages, /up pings) may start the scheduler once a minute: no hPanel cron needed.
        $middleware->append(RunWebCron::class);

        $middleware->web(append: [
            SetLocale::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            EnsureAccountIsSecure::class,
            SecurityHeaders::class,
            BookOfflineFormOnce::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

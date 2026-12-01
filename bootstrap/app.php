<?php

use App\Exceptions\Handler;
use App\Http\Controllers\MetricsController;
use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\RecordHttpMetrics;
use App\Http\Middleware\InstanceHeader;
use App\Http\Middleware\RejectMalformedJson;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Requirement 6: outside the web/api groups (no session, no rate limit)
        then: function () {
            Route::get('/metrics', MetricsController::class)->name('metrics');
        },
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        [
            'middleware' => ['api', 'auth:api'],
        ]
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->prepend(AssignCorrelationId::class);
        $middleware->prepend(RecordHttpMetrics::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->append(InstanceHeader::class);
        $middleware->throttleApi();
        $middleware->prependToGroup('api', RejectMalformedJson::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        Handler::register($exceptions);
    })->create();

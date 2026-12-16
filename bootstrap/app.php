<?php

use App\Http\Middleware\AttachApiTraceId;
use App\Http\Middleware\EnsurePortfolioToken;
use App\Http\Middleware\RecordInAppActivity;
use App\Support\ApiResponse;
use App\Support\TraceId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AttachApiTraceId::class);
        $middleware->alias([
            'activity.notification' => RecordInAppActivity::class,
            'portfolio.token' => EnsurePortfolioToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->context(fn (): array => [
            'trace_id' => TraceId::current(),
        ]);

        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error('Unauthenticated.', [], 401);
            }
        });

        // Keep the {isExecute, data, msg, errors} envelope for controllers that validate inline or use findOrFail().
        $exceptions->render(function (ValidationException $exception, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error('Validation failed', [], 422, $exception->errors());
            }
        });

        // Laravel turns findOrFail()'s ModelNotFoundException into a NotFoundHttpException before render callbacks run.
        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return ApiResponse::error($exception->getPrevious() instanceof ModelNotFoundException ? 'Record not found.' : 'Route not found.', [], 404);
            }
        });
    })->create();

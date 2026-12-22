<?php

use Illuminate\Support\Facades\Route;
use MiniQL\Http\Controllers\MiniQLController;
use MiniQL\Http\Middleware\MiniQLRateLimit;
use MiniQL\Http\Middleware\MiniQLRequireAuth;

$prefix     = config('miniql.route.prefix', 'api/miniql');
$middleware = config('miniql.route.middleware', ['api']);
$name       = config('miniql.route.name', 'miniql');

// Main query/mutation endpoint
Route::prefix($prefix)
    ->middleware(array_merge($middleware, [MiniQLRequireAuth::class, MiniQLRateLimit::class]))
    ->name($name . '.')
    ->group(function () {
        Route::post('/', MiniQLController::class)->name('endpoint');
    });

// Schema introspection — has its own (additional) middleware, e.g. ['auth:sanctum'].
Route::prefix($prefix)
    ->middleware(array_merge(
        $middleware,
        config('miniql.introspection.middleware', []),
        [MiniQLRequireAuth::class, MiniQLRateLimit::class]
    ))
    ->name($name . '.')
    ->group(function () {
        Route::get('/schema', [MiniQLController::class, 'schema'])->name('schema');
    });

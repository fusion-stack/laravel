<?php

declare(strict_types=1);

use FusionStack\Laravel\Docs\DocsController;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

/*
 * The API reference, at `api.docs.path` behind `api.docs.middleware`. Loaded by the service
 * provider; reads the config when routes are registered, so route caching keeps it.
 */
if (! Config::boolean('api.docs.enabled')) {
    return;
}

Route::prefix(Config::string('api.docs.path', 'docs'))
    ->middleware(Config::array('api.docs.middleware', []))
    ->name('fusion-stack.docs.')
    ->group(function (): void {
        Route::get('/', [DocsController::class, 'reference'])->name('reference');
        Route::get('openapi.json', [DocsController::class, 'openapi'])->name('openapi');
        Route::get('changelog', [DocsController::class, 'changelog'])->name('changelog');
    });

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Controlling\Http\ShareController;

// S-1922: looking at a shared one needs no right of its own, each card asks for the rights of its figure; sharing has one.
Route::middleware(['web', 'auth', 'verified', 'module:controlling'])->prefix('controlling/dashboards')->name('controlling.dashboards.')->group(function () {
    Route::middleware('access:self')->group(function () {
        Route::get('shared', [ShareController::class, 'index'])->name('shared');
        Route::put('{dashboard}/beside', [ShareController::class, 'beside'])->whereUlid('dashboard')->name('beside');
        Route::post('{dashboard}/copy', [ShareController::class, 'copy'])->whereUlid('dashboard')->name('copy');
        // Its owner can always end sharing; sharing itself asks for controlling.share and a license in the domain.
        Route::put('{dashboard}/shares', [ShareController::class, 'update'])->whereUlid('dashboard')->withoutMiddleware('module:controlling')->middleware('module:controlling,ending')->name('share');
    });
    Route::get('{dashboard}/shares', [ShareController::class, 'edit'])->whereUlid('dashboard')->middleware('permission:controlling.share')->name('shares');
    Route::middleware('permission:core.settings.manage')->group(function () {
        Route::post('left/{dashboard}', [ShareController::class, 'takeOver'])->whereUlid('dashboard')->name('take_over');
        Route::delete('left/{dashboard}', [ShareController::class, 'removeLeft'])->whereUlid('dashboard')->withoutMiddleware('module:controlling')->middleware('module:controlling,ending')->name('remove_left');
    });
});

Route::prefix('api/v1/controlling/dashboards')->name('api.v1.controlling.dashboards.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:controlling'])
    ->group(function () {
        Route::get('shared', [ShareController::class, 'apiIndex'])->middleware(['scope:controlling:read', 'access:self'])->name('shared');
        Route::put('{dashboard}/beside', [ShareController::class, 'apiBeside'])->whereUlid('dashboard')->middleware(['scope:controlling:write', 'access:self'])->name('beside');
        Route::post('{dashboard}/copy', [ShareController::class, 'apiCopy'])->whereUlid('dashboard')->middleware(['scope:controlling:write', 'access:self'])->name('copy');
        Route::get('{dashboard}/shares', [ShareController::class, 'show'])->whereUlid('dashboard')->middleware(['scope:controlling:read', 'permission:controlling.share'])->name('shares');
        Route::put('{dashboard}/shares', [ShareController::class, 'apiUpdate'])->whereUlid('dashboard')->withoutMiddleware('module:controlling')->middleware(['module:controlling,ending', 'scope:controlling:write', 'access:self'])->name('share');
        Route::get('left', [ShareController::class, 'apiLeft'])->middleware(['scope:core:admin', 'permission:core.settings.manage'])->name('left');
        Route::post('left/{dashboard}', [ShareController::class, 'apiTakeOver'])->whereUlid('dashboard')->middleware(['scope:core:admin', 'permission:core.settings.manage'])->name('take_over');
        Route::delete('left/{dashboard}', [ShareController::class, 'apiRemoveLeft'])->whereUlid('dashboard')->withoutMiddleware('module:controlling')->middleware(['module:controlling,ending', 'scope:core:admin', 'permission:core.settings.manage'])->name('remove_left');
    });

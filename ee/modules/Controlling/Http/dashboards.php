<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Controlling\Http\DashboardController;

// S-2048: the own dashboards of who is signed in; each card asks for the rights of its figure. Removing works without a license too.
Route::middleware(['web', 'auth', 'verified', 'module:controlling', 'access:self'])->prefix('controlling/dashboards')->name('controlling.dashboards.')->group(function () {
    Route::get('arrange', [DashboardController::class, 'create'])->name('create');
    Route::post('', [DashboardController::class, 'store'])->name('store');
    Route::post('reset', [DashboardController::class, 'reset'])->withoutMiddleware('module:controlling')->middleware('module:controlling,ending')->name('reset');
    Route::get('{dashboard}', [DashboardController::class, 'show'])->whereUlid('dashboard')->middleware('throttle:60,1,controlling-dashboard')->name('show');
    Route::get('{dashboard}/arrange', [DashboardController::class, 'edit'])->whereUlid('dashboard')->name('edit');
    Route::put('{dashboard}', [DashboardController::class, 'update'])->whereUlid('dashboard')->name('update');
    Route::delete('{dashboard}', [DashboardController::class, 'destroy'])->whereUlid('dashboard')->withoutMiddleware('module:controlling')->middleware('module:controlling,ending')->name('destroy');
});

Route::prefix('api/v1/controlling/dashboards')->name('api.v1.controlling.dashboards.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:controlling', 'access:self'])
    ->group(function () {
        Route::get('', [DashboardController::class, 'apiIndex'])->middleware('scope:controlling:read')->name('index');
        Route::post('', [DashboardController::class, 'apiStore'])->middleware('scope:controlling:write')->name('store');
        Route::delete('', [DashboardController::class, 'apiReset'])->withoutMiddleware('module:controlling')->middleware(['module:controlling,ending', 'scope:controlling:write'])->name('reset');
        Route::get('{dashboard}', [DashboardController::class, 'apiShow'])->whereUlid('dashboard')->middleware(['scope:controlling:read', 'throttle:60,1,controlling-dashboard'])->name('show');
        Route::put('{dashboard}', [DashboardController::class, 'apiUpdate'])->whereUlid('dashboard')->middleware('scope:controlling:write')->name('update');
        Route::delete('{dashboard}', [DashboardController::class, 'apiDestroy'])->whereUlid('dashboard')->withoutMiddleware('module:controlling')->middleware(['module:controlling,ending', 'scope:controlling:write'])->name('destroy');
    });

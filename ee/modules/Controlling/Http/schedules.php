<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Controlling\Http\ScheduleController;

// S-1924: own schedules only; sending to others asks for controlling.share in the domain.
Route::middleware(['web', 'auth', 'verified', 'module:controlling'])->prefix('controlling/schedules')->name('controlling.schedules.')->group(function () {
    Route::middleware('permission:controlling.view,anywhere')->group(function () {
        Route::get('', [ScheduleController::class, 'index'])->name('index');
        Route::post('', [ScheduleController::class, 'store'])->name('store');
        Route::put('{schedule}', [ScheduleController::class, 'update'])->whereUlid('schedule')->name('update');
        Route::delete('{schedule}', [ScheduleController::class, 'destroy'])->whereUlid('schedule')->withoutMiddleware('module:controlling')->middleware('module:controlling,ending')->name('destroy');
    });
    Route::post('{schedule}/take-over', [ScheduleController::class, 'takeOver'])->whereUlid('schedule')->middleware(['permission:core.settings.manage', 'permission:controlling.view,anywhere'])->name('take_over');
});

Route::prefix('api/v1/controlling/schedules')->name('api.v1.controlling.schedules.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:controlling'])
    ->group(function () {
        Route::middleware('permission:controlling.view,anywhere')->group(function () {
            Route::get('', [ScheduleController::class, 'apiIndex'])->middleware('scope:controlling:read')->name('index');
            Route::post('', [ScheduleController::class, 'apiStore'])->middleware('scope:controlling:write')->name('store');
            Route::put('{schedule}', [ScheduleController::class, 'apiUpdate'])->whereUlid('schedule')->middleware('scope:controlling:write')->name('update');
            Route::delete('{schedule}', [ScheduleController::class, 'apiDestroy'])->whereUlid('schedule')->withoutMiddleware('module:controlling')->middleware(['module:controlling,ending', 'scope:controlling:write'])->name('destroy');
        });
        Route::post('{schedule}/take-over', [ScheduleController::class, 'apiTakeOver'])->whereUlid('schedule')->middleware(['scope:core:admin', 'permission:core.settings.manage', 'permission:controlling.view,anywhere'])->name('take_over');
    });

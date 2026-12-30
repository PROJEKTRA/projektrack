<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Planning\Http\AllocationController;
use Modules\Planning\Http\CapacityController;

// S-1925, S-1926: the right in one project at least; the controllers ask for it in the project concerned, and another one is not there at all.
Route::middleware(['web', 'auth', 'verified', 'module:planning', 'throttle:120,1'])->prefix('planning')->name('planning.')->group(function () {
    Route::get('/', [CapacityController::class, 'index'])->middleware('permission:planning.view,anywhere')->name('capacity');
    Route::controller(AllocationController::class)->group(function () {
        Route::get('projects/{project}', 'show')->whereUlid('project')->middleware('permission:planning.view,anywhere')->name('project');
        Route::middleware('permission:planning.plan,anywhere')->prefix('allocations')->name('allocations.')->group(function () {
            Route::get('preview', 'preview')->middleware(KeepFlash::class)->name('preview');
            Route::post('/', 'store')->name('store');
            Route::put('{allocation}', 'update')->whereUlid('allocation')->name('update');
            Route::delete('{allocation}', 'destroy')->whereUlid('allocation')->name('destroy');
        });
    });
});

Route::prefix('api/v1/planning')->name('api.v1.planning.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:planning'])
    ->group(function () {
        Route::get('capacity', [CapacityController::class, 'show'])->middleware(['scope:planning:read', 'permission:planning.view,anywhere'])->name('capacity');
        Route::controller(AllocationController::class)->prefix('allocations')->name('allocations.')->group(function () {
            Route::get('/', 'index')->middleware(['scope:planning:read', 'permission:planning.view,anywhere'])->name('index');
            Route::get('preview', 'preview')->middleware(['scope:planning:read', 'permission:planning.plan,anywhere'])->name('preview');
            Route::middleware(['scope:planning:write', 'permission:planning.plan,anywhere'])->group(function () {
                Route::post('/', 'apiStore')->name('store');
                Route::put('{allocation}', 'apiUpdate')->whereUlid('allocation')->name('update');
                Route::delete('{allocation}', 'apiDestroy')->whereUlid('allocation')->name('destroy');
            });
        });
    });

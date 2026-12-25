<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Workflow\Http\WorkflowApiController;
use Modules\Workflow\Http\WorkflowController;

// States and transitions (PRD-WF-01, PRD-WF-02).
Route::middleware(['web', 'auth', 'verified', 'module:workflow', 'permission:workflow.view'])->prefix('workflows')->name('workflow.')->controller(WorkflowController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('{workflow}', 'show')->whereUlid('workflow')->name('show');
    Route::middleware(['permission:workflow.design', 'throttle:30,1'])->group(function () {
        Route::post('/', 'store')->name('store');
        Route::put('{workflow}', 'publish')->whereUlid('workflow')->name('publish');
        Route::delete('{workflow}', 'destroy')->whereUlid('workflow')->name('destroy');
    });
});

Route::prefix('api/v1/workflows')->name('api.v1.workflow.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:workflow', 'permission:workflow.view'])
    ->controller(WorkflowApiController::class)
    ->group(function () {
        Route::middleware('scope:workflow:read')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{workflow}', 'show')->whereUlid('workflow')->name('show');
            Route::get('{workflow}/versions/{version}', 'version')->whereUlid('workflow')->whereNumber('version')->name('version');
        });
        Route::middleware(['scope:workflow:write', 'permission:workflow.design', 'throttle:30,1'])->group(function () {
            Route::post('/', 'store')->name('store');
            Route::put('{workflow}', 'publish')->whereUlid('workflow')->name('publish');
            Route::delete('{workflow}', 'destroy')->whereUlid('workflow')->name('destroy');
        });
    });

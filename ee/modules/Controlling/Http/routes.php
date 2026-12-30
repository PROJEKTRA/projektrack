<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Controlling\Http\EarnedValueController;

// S-1918: the right in one project at least; the controller asks for it in this project, and another one is not there at all.
Route::middleware(['web', 'auth', 'verified', 'module:controlling', 'permission:controlling.view,anywhere'])->prefix('controlling')->name('controlling.')->group(function () {
    Route::get('projects/{project}/earned-value', [EarnedValueController::class, 'index'])->whereUlid('project')->name('earned_value');
});

Route::prefix('api/v1/controlling')->name('api.v1.controlling.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:controlling'])
    ->group(function () {
        Route::get('projects/{project}/earned-value', [EarnedValueController::class, 'show'])->whereUlid('project')->middleware(['scope:controlling:read', 'permission:controlling.view,anywhere'])->name('earned_value');
    });

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\CommandWindow\Http\CommandController;

Route::middleware(['web', 'auth', 'verified', 'module:command_window', 'permission:ai.use'])->prefix('command-window')->name('command_window.')->group(function () {
    Route::get('/', [CommandController::class, 'index'])->name('index');
    Route::post('proposal', [CommandController::class, 'web'])->middleware(['throttle:20,1', KeepFlash::class])->name('propose');
    // Up to twenty steps of one command (S-1863).
    Route::post('run', [CommandController::class, 'run'])->middleware(['throttle:60,1', KeepFlash::class])->name('run');
});

Route::middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:command_window', 'scope:command_window:write', 'permission:ai.use'])->prefix('api/v1/command-window')->name('api.v1.command_window.')->group(function () {
    Route::post('proposal', [CommandController::class, 'api'])->middleware('throttle:20,1')->name('propose');
    Route::post('run', [CommandController::class, 'apiRun'])->middleware('throttle:60,1')->name('run');
});

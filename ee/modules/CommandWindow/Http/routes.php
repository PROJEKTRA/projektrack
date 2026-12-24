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
});

Route::middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:command_window', 'scope:command_window:write', 'permission:ai.use', 'throttle:20,1'])
    ->post('api/v1/command-window/proposal', [CommandController::class, 'api'])->name('api.v1.command_window.propose');

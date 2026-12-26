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
    Route::post('proposal', [CommandController::class, 'web'])->middleware(['throttle:20,1,assistant-propose', KeepFlash::class])->name('propose');
    // A document (S-1864): what it can be for, its text, and what follows from it.
    Route::get('documents', [CommandController::class, 'purposes'])->middleware(KeepFlash::class)->name('documents');
    Route::post('documents', [CommandController::class, 'open'])->middleware(['throttle:20,1,assistant-open', KeepFlash::class])->name('documents.open');
    Route::post('documents/picture', [CommandController::class, 'picture'])->middleware(['throttle:20,1,assistant-picture', KeepFlash::class])->name('documents.picture');
    Route::post('documents/proposal', [CommandController::class, 'document'])->middleware(['throttle:20,1,assistant-read', KeepFlash::class])->name('documents.propose');
    // Up to twenty steps of one command (S-1863).
    Route::post('run', [CommandController::class, 'run'])->middleware(['throttle:60,1,assistant-run', KeepFlash::class])->name('run');
});

Route::middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:command_window', 'scope:command_window:write', 'permission:ai.use'])->prefix('api/v1/command-window')->name('api.v1.command_window.')->group(function () {
    Route::post('proposal', [CommandController::class, 'api'])->middleware('throttle:20,1,assistant-propose')->name('propose');
    Route::get('documents', [CommandController::class, 'apiPurposes'])->name('documents');
    Route::post('documents', [CommandController::class, 'apiOpen'])->middleware('throttle:20,1,assistant-open')->name('documents.open');
    Route::post('documents/picture', [CommandController::class, 'apiPicture'])->middleware('throttle:20,1,assistant-picture')->name('documents.picture');
    Route::post('documents/proposal', [CommandController::class, 'apiDocument'])->middleware('throttle:20,1,assistant-read')->name('documents.propose');
    Route::post('run', [CommandController::class, 'apiRun'])->middleware('throttle:60,1,assistant-run')->name('run');
});

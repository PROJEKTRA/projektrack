<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Ai\Http\AiController;
use Modules\Ai\Http\DecisionController;

// Keys and where data goes to: only after the password was confirmed (PRD-AI-02, PRD-AI-03).
Route::middleware(['web', 'auth', 'verified', 'module:ai', 'permission:ai.settings.manage', RequirePassword::class])->prefix('admin/ai')->name('ai.')->controller(AiController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::put('/', 'update')->middleware('sensitive:ai')->name('update');
    Route::post('providers', 'store')->middleware(['sensitive:ai', 'throttle:30,1'])->name('providers.store');
    Route::put('providers/{provider}', 'change')->whereUlid('provider')->middleware('sensitive:ai')->name('providers.update');
    Route::post('providers/{provider}/try', 'try')->whereUlid('provider')->middleware('throttle:20,1')->name('providers.try');
    Route::delete('providers/{provider}', 'destroy')->whereUlid('provider')->middleware('sensitive:ai')->name('providers.destroy');
    Route::put('uses/{use}', 'use')->where('use', '[a-z_]+\.[a-z_]+')->middleware('sensitive:ai')->name('uses.update');
});

// Whoever asked says what became of it.
Route::middleware(['web', 'auth', 'verified', 'module:ai', 'access:self', KeepFlash::class])->post('ai/requests/{asked}', [DecisionController::class, 'web'])->whereUlid('asked')->name('ai.decide');

Route::prefix('api/v1/ai')->name('api.v1.ai.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:ai'])
    ->group(function () {
        Route::get('usage', [AiController::class, 'usage'])->middleware(['scope:ai:read', 'permission:ai.settings.manage'])->name('usage');
        Route::post('requests/{asked}', [DecisionController::class, 'api'])->whereUlid('asked')->middleware('scope:ai:write')->name('decide');
    });

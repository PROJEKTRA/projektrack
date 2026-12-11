<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Dunning\Http\DunningApiController;
use Modules\Dunning\Http\DunningController;

// Reminders for overdue invoices (PRD-INV-17).
Route::middleware(['web', 'auth', 'verified', 'module:dunning', 'permission:dunning.view'])->prefix('dunning')->name('dunning.')->controller(DunningController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'issue')->middleware(['permission:dunning.run', 'throttle:20,1'])->name('issue');
    Route::get('levels', 'levels')->middleware('permission:dunning.levels.manage')->name('levels');
    Route::put('levels', 'saveLevels')->middleware('permission:dunning.levels.manage')->name('levels.update');
    Route::put('holds/{invoice}', 'hold')->whereUlid('invoice')->middleware('permission:dunning.run')->name('hold');
    Route::delete('holds/{invoice}', 'release')->whereUlid('invoice')->middleware('permission:dunning.run')->name('release');
    Route::get('notices/{notice}/pdf', 'pdf')->whereUlid('notice')->middleware('throttle:60,1')->name('pdf');
    Route::post('notices/{notice}/send', 'send')->whereUlid('notice')->middleware(['permission:dunning.run', 'throttle:20,1'])->name('send');
});

Route::prefix('api/v1/dunning')->name('api.v1.dunning.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:dunning', 'permission:dunning.view'])
    ->controller(DunningApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('scope:dunning:read')->name('index');
        Route::post('/', 'issue')->middleware(['scope:dunning:write', 'permission:dunning.run', 'throttle:20,1'])->name('issue');
        Route::get('notices', 'notices')->middleware('scope:dunning:read')->name('notices');
        Route::get('notices/{notice}/pdf', 'pdf')->whereUlid('notice')->middleware(['scope:dunning:read', 'throttle:60,1'])->name('pdf');
        Route::post('notices/{notice}/send', 'send')->whereUlid('notice')->middleware(['scope:dunning:write', 'permission:dunning.run', 'throttle:20,1'])->name('send');
        Route::put('holds/{invoice}', 'hold')->whereUlid('invoice')->middleware(['scope:dunning:write', 'permission:dunning.run'])->name('hold');
        Route::delete('holds/{invoice}', 'release')->whereUlid('invoice')->middleware(['scope:dunning:write', 'permission:dunning.run'])->name('release');
        Route::get('levels', 'levels')->middleware(['scope:dunning:read', 'permission:dunning.levels.manage'])->name('levels');
        Route::put('levels', 'saveLevels')->middleware(['scope:dunning:write', 'permission:dunning.levels.manage'])->name('levels.update');
    });

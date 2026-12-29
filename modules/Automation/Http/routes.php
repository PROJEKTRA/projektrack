<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Automation\Http\RuleApiController;
use Modules\Automation\Http\RuleController;

// Rules (PRD-AUTO-01, PRD-AUTO-06). The controllers check the project of each rule.
Route::middleware(['web', 'auth', 'verified', 'module:automation', 'access:self'])->prefix('automation')->name('automation.')->controller(RuleController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('new', 'create')->name('create');
    Route::get('log', 'runs')->middleware('permission:automation.logs.view,anywhere')->name('log');
    Route::get('choices', 'choices')->middleware('permission:automation.manage,anywhere')->name('choices');
    Route::post('/', 'store')->middleware('permission:automation.manage,anywhere')->name('store');
    Route::post('try', 'try')->middleware(['permission:automation.manage,anywhere', 'throttle:30,1'])->name('try');
    Route::post('try/count', 'count')->middleware(['permission:automation.manage,anywhere', 'throttle:6,1,automation-count'])->name('count');
    Route::get('events', 'events')->middleware(['permission:automation.manage,anywhere', 'throttle:30,1,automation-events'])->name('events');
    Route::get('{rule}', 'show')->whereUlid('rule')->name('show');
    Route::put('{rule}', 'update')->whereUlid('rule')->name('update');
    Route::put('{rule}/switch', 'switch')->whereUlid('rule')->name('switch');
    // Lending the rights of an account asks each time (S-2006); the API is closed to connected apps for it.
    Route::put('{rule}/runs-as', 'runAs')->whereUlid('rule')->middleware('sensitive:automation_accounts')->name('runs_as');
    Route::delete('{rule}', 'destroy')->whereUlid('rule')->name('destroy');
    Route::post('{rule}/start', 'start')->whereUlid('rule')->middleware('throttle:60,1')->name('start');
});

Route::prefix('api/v1/automation')->name('api.v1.automation.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:automation'])
    ->controller(RuleApiController::class)
    ->group(function () {
        Route::middleware('scope:automation:read')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('choices', 'choices')->middleware('permission:automation.manage,anywhere')->name('choices');
            Route::get('events', 'events')->middleware(['permission:automation.manage,anywhere', 'throttle:30,1,automation-events'])->name('events');
            Route::get('runs', 'all')->middleware('permission:automation.logs.view,anywhere')->name('log');
            Route::get('{rule}', 'show')->whereUlid('rule')->name('show');
            Route::get('{rule}/runs', 'runs')->whereUlid('rule')->name('runs');
        });
        Route::middleware('scope:automation:write')->group(function () {
            Route::post('/', 'store')->middleware('permission:automation.manage,anywhere')->name('store');
            Route::post('try', 'try')->middleware(['permission:automation.manage,anywhere', 'throttle:30,1'])->name('try');
            Route::post('try/count', 'count')->middleware(['permission:automation.manage,anywhere', 'throttle:6,1,automation-count'])->name('count');
            Route::put('{rule}', 'update')->whereUlid('rule')->name('update');
            Route::put('{rule}/switch', 'switch')->whereUlid('rule')->name('switch');
            Route::put('{rule}/runs-as', 'runAs')->whereUlid('rule')->name('runs_as');
            Route::delete('{rule}', 'destroy')->whereUlid('rule')->name('destroy');
            Route::post('{rule}/start', 'start')->whereUlid('rule')->middleware('throttle:60,1')->name('start');
        });
    });

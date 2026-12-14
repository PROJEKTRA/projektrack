<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Quotes\Http\QuoteApiController;
use Modules\Quotes\Http\QuoteController;

// Quotes (S-0995 to S-0997). The customer uses the shared link of the core.
Route::middleware(['web', 'auth', 'verified', 'module:quotes', 'permission:quotes.view'])->prefix('quotes')->name('quotes.')->controller(QuoteController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('export', 'export')->middleware('throttle:10,1')->name('export');
    Route::post('/', 'store')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('store');
    Route::prefix('{quote}')->whereUlid('quote')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::put('/', 'update')->middleware('permission:quotes.create')->name('update');
        Route::delete('/', 'discard')->middleware('permission:quotes.create')->name('discard');
        Route::get('pdf', 'pdf')->middleware('throttle:60,1')->name('pdf');
        Route::get('docx', 'docx')->middleware('throttle:60,1')->name('docx');
        Route::get('costing', 'costing')->middleware(['permission:rates.view_cost', 'throttle:60,1'])->name('costing');
        Route::post('duplicate', 'duplicate')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('duplicate');
        Route::post('send', 'send')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('send');
        Route::post('link', 'link')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('link');
        Route::delete('links', 'endLinks')->middleware('permission:quotes.send')->name('links.end');
        Route::post('decision', 'decide')->middleware('permission:quotes.send')->name('decide');
        Route::post('project', 'project')->middleware(['permission:quotes.convert', 'permission:projects.create', 'throttle:20,1'])->name('project');
        Route::post('invoice', 'invoice')->middleware(['permission:quotes.convert', 'permission:invoices.create', 'throttle:20,1'])->name('invoice');
    });
});

Route::prefix('api/v1/quotes')->name('api.v1.quotes.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:quotes', 'permission:quotes.view'])
    ->controller(QuoteApiController::class)
    ->group(function () {
        Route::middleware('scope:quotes:read')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('export', 'export')->middleware('throttle:10,1')->name('export');
            Route::get('{quote}', 'show')->whereUlid('quote')->name('show');
            Route::get('{quote}/pdf', 'pdf')->whereUlid('quote')->middleware('throttle:60,1')->name('pdf');
            Route::get('{quote}/docx', 'docx')->whereUlid('quote')->middleware('throttle:60,1')->name('docx');
            Route::get('{quote}/costing', 'costing')->whereUlid('quote')->middleware(['scope:rates:read', 'permission:rates.view_cost', 'throttle:60,1'])->name('costing');
        });
        Route::middleware('scope:quotes:write')->group(function () {
            Route::post('/', 'store')->middleware('permission:quotes.create')->name('store');
            Route::put('{quote}', 'update')->whereUlid('quote')->middleware('permission:quotes.create')->name('update');
            Route::delete('{quote}', 'discard')->whereUlid('quote')->middleware('permission:quotes.create')->name('discard');
            Route::post('{quote}/duplicate', 'duplicate')->whereUlid('quote')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('duplicate');
            Route::post('{quote}/send', 'send')->whereUlid('quote')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('send');
            Route::post('{quote}/link', 'link')->whereUlid('quote')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('link');
            Route::delete('{quote}/links', 'endLinks')->whereUlid('quote')->middleware('permission:quotes.send')->name('links.end');
            Route::post('{quote}/decision', 'decide')->whereUlid('quote')->middleware('permission:quotes.send')->name('decide');
            Route::post('{quote}/invoice', 'invoice')->whereUlid('quote')->middleware(['scope:invoices:write', 'permission:quotes.convert', 'permission:invoices.create', 'throttle:20,1'])->name('invoice');
            Route::post('{quote}/project', 'project')->whereUlid('quote')->middleware(['scope:projects:write', 'scope:rates:write', 'permission:quotes.convert', 'permission:projects.create', 'throttle:20,1'])->name('project');
        });
    });

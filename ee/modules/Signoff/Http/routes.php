<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Signoff\Http\SignoffApiController;
use Modules\Signoff\Http\SignoffController;

// Approval of reports by the customer (PRD-REP-10). Project leads ask for those of
// their projects: the query holds the right, not the route. The customer uses the
// shared link of the core.
Route::middleware(['web', 'auth', 'verified', 'module:signoff', 'access:self'])->prefix('signoffs')->name('signoff.')->controller(SignoffController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('{report}/send', 'send')->whereUlid('report')->middleware('throttle:20,1')->name('send');
    Route::post('{report}/link', 'link')->whereUlid('report')->middleware('throttle:20,1')->name('link');
    Route::delete('{report}', 'withdraw')->whereUlid('report')->name('withdraw');
});

Route::prefix('api/v1/signoffs')->name('api.v1.signoff.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:signoff'])
    ->controller(SignoffApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('scope:signoff:read')->name('index');
        Route::post('{report}/send', 'send')->whereUlid('report')->middleware(['scope:signoff:write', 'throttle:20,1'])->name('send');
        Route::post('{report}/link', 'link')->whereUlid('report')->middleware(['scope:signoff:write', 'throttle:20,1'])->name('link');
        Route::delete('{report}', 'withdraw')->whereUlid('report')->middleware('scope:signoff:write')->name('withdraw');
    });

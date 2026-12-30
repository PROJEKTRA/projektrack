<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\AutomationPro\Http\AccountController;
use Modules\AutomationPro\Http\ApprovalController;
use Modules\AutomationPro\Http\ConnectionController;
use Modules\AutomationPro\Http\HookController;

// Other systems call here; the token in the address is the key.
Route::post('hooks/{token}', HookController::class)->where('token', '[A-Za-z0-9]{43}')
    ->middleware(['throttle:60,1', 'module:automation_pro', 'access:public'])->name('automation_pro.hook');

Route::middleware(['web', 'auth', 'verified', 'module:automation_pro', 'permission:automation_pro.connections.manage'])->prefix('automation/connections')->name('automation_pro.connections.')->controller(ConnectionController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    // A connection holds a secret: making and removing one asks each time (S-1712).
    Route::post('/', 'store')->middleware('sensitive:automation_connections')->name('store');
    Route::delete('{connection}', 'destroy')->whereUlid('connection')->middleware('sensitive:automation_connections')->name('destroy');
});

Route::middleware(['web', 'auth', 'verified', 'module:automation_pro', 'permission:automation_pro.service_actor.manage'])->prefix('automation/accounts')->name('automation_pro.accounts.')->controller(AccountController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    // An account acts with its roles while nobody looks: every change asks each time (S-2006).
    Route::post('/', 'store')->middleware('sensitive:automation_accounts')->name('store');
    Route::put('{account}', 'update')->whereUlid('account')->middleware('sensitive:automation_accounts')->name('update');
    Route::delete('{account}', 'destroy')->whereUlid('account')->middleware('sensitive:automation_accounts')->name('destroy');
});

// Whoever was asked decides, whatever their role.
Route::middleware(['web', 'auth', 'verified', 'module:automation_pro', 'access:self'])->prefix('approvals')->name('automation_pro.approvals.')->controller(ApprovalController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('{approval}', 'show')->whereUlid('approval')->name('show');
    Route::post('{approval}', 'decide')->whereUlid('approval')->name('decide');
});

Route::prefix('api/v1')->name('api.v1.automation_pro.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:automation_pro'])
    ->group(function () {
        Route::controller(ConnectionController::class)->prefix('automation-connections')->middleware('permission:automation_pro.connections.manage')->group(function () {
            Route::get('/', 'list')->middleware('scope:automation_pro:read')->name('connections.index');
            Route::post('/', 'add')->middleware('scope:automation_pro:write')->name('connections.store');
            Route::delete('{connection}', 'remove')->whereUlid('connection')->middleware('scope:automation_pro:write')->name('connections.destroy');
        });
        Route::controller(AccountController::class)->prefix('automation-accounts')->middleware('permission:automation_pro.service_actor.manage')->group(function () {
            Route::get('/', 'list')->middleware('scope:automation_pro:read')->name('accounts.index');
            Route::post('/', 'add')->middleware('scope:automation_pro:write')->name('accounts.store');
            Route::put('{account}', 'change')->whereUlid('account')->middleware('scope:automation_pro:write')->name('accounts.update');
            Route::delete('{account}', 'remove')->whereUlid('account')->middleware('scope:automation_pro:write')->name('accounts.destroy');
        });
        Route::controller(ApprovalController::class)->prefix('approvals')->group(function () {
            Route::get('/', 'list')->middleware('scope:automation_pro:read')->name('approvals.index');
            Route::get('{approval}', 'one')->whereUlid('approval')->middleware('scope:automation_pro:read')->name('approvals.show');
            Route::post('{approval}', 'vote')->whereUlid('approval')->middleware('scope:automation_pro:write')->name('approvals.decide');
        });
    });

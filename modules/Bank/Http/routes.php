<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Support\Facades\Route;
use Modules\Bank\Http\BankController;

// Bank accounts and statements (S-1727): the statements show private payments, so only those with the right see them.
Route::middleware(['web', 'auth', 'verified', 'module:bank'])->prefix('bank')->name('bank.')->controller(BankController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:bank.view')->name('index');
    Route::post('accounts', 'store')->middleware(['permission:bank.accounts.manage', 'throttle:20,1'])->name('accounts.store');
    Route::get('accounts/{account}', 'show')->whereUlid('account')->middleware('permission:bank.view')->name('accounts.show');
    // Matching books money on invoices: the right to match here and the right to record payments there are both needed.
    Route::post('transactions/{transaction}/match', 'match')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.match');
    Route::post('transactions/{transaction}/ignore', 'ignore')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.ignore');
    Route::post('matches/{match}/undo', 'undo')->whereUlid('match')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('matches.undo');
    Route::post('accounts/{account}/import', 'import')->whereUlid('account')->middleware(['permission:bank.import', 'throttle:20,1'])->name('accounts.import');
});

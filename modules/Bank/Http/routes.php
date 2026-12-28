<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Bank\Http\BankApiController;
use Modules\Bank\Http\BankController;
use Modules\Bank\Http\CashApiController;
use Modules\Bank\Http\CashController;

// Bank accounts and statements (S-1727): the statements show private payments, so only those with the right see them.
Route::middleware(['web', 'auth', 'verified', 'module:bank'])->prefix('bank')->name('bank.')->controller(BankController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:bank.view')->name('index');
    Route::post('accounts', 'store')->middleware(['permission:bank.accounts.manage', 'throttle:20,1'])->name('accounts.store');
    Route::get('accounts/{account}', 'show')->whereUlid('account')->middleware('permission:bank.view')->name('accounts.show');
    // Matching books money on invoices: the right to match here and the right to record payments there are both needed.
    Route::post('transactions/{transaction}/match', 'match')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.match');
    Route::post('transactions/{transaction}/ignore', 'ignore')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.ignore');
    Route::post('accounts/{account}/match-clear', 'matchClear')->whereUlid('account')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:20,1'])->name('accounts.match_clear');
    Route::post('transactions/{transaction}/forget', 'forget')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.forget');
    Route::post('transactions/{transaction}/receipts', 'addReceipt')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:30,1'])->name('receipts.add');
    Route::get('receipts/{receipt}', 'receipt')->whereUlid('receipt')->middleware(['permission:bank.view', RequirePassword::class, 'throttle:30,1'])->name('receipts.file');
    Route::post('matches/{match}/undo', 'undo')->whereUlid('match')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('matches.undo');
    // Paying back expenses seen in the bank: the right to match here and the right to mark expenses paid there.
    Route::post('transactions/{transaction}/payout', 'payout')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'permission:expenses.approve', 'throttle:60,1'])->name('transactions.payout');
    Route::post('transactions/{transaction}/payout/undo', 'undoPayout')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'permission:expenses.approve', 'throttle:60,1'])->name('transactions.payout_undo');
    // Paying an invoice of a supplier: the right on those invoices is asked by the module that keeps them.
    Route::post('transactions/{transaction}/supplier-invoice', 'paySupplier')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.supplier');
    Route::post('transactions/{transaction}/supplier-invoice/undo', 'undoSupplier')->whereUlid('transaction')->middleware(['permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.supplier_undo');
    Route::post('accounts/{account}/import', 'import')->whereUlid('account')->middleware(['permission:bank.import', 'throttle:20,1'])->name('accounts.import');
    Route::get('statements/{statement}/file', 'file')->whereUlid('statement')->middleware(['permission:bank.view', RequirePassword::class, 'throttle:20,1'])->name('statements.file');
    Route::get('accounts/{account}/transfer', 'transfer')->whereUlid('account')->middleware(['permission:bank.view', RequirePassword::class, 'throttle:10,1'])->name('accounts.transfer');
});

// The cash book (S-1733): read with the right to see the bank, written only with its own right.
Route::middleware(['web', 'auth', 'verified', 'module:bank'])->prefix('bank/cash')->name('bank.cash.')->controller(CashController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:bank.view')->name('index');
    Route::post('entries', 'store')->middleware(['permission:bank.view', 'permission:bank.cash.write', 'throttle:60,1'])->name('store');
    Route::post('entries/{cash}/correct', 'correct')->whereUlid('cash')->middleware(['permission:bank.view', 'permission:bank.cash.write', 'throttle:60,1'])->name('correct');
    Route::post('seal', 'seal')->middleware(['permission:bank.view', 'permission:bank.cash.write', 'throttle:20,1'])->name('seal');
    Route::get('export', 'export')->middleware(['permission:bank.view', RequirePassword::class, 'throttle:20,1'])->name('export');
});

Route::prefix('api/v1/bank')->name('api.v1.bank.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:bank'])
    ->controller(BankApiController::class)
    ->group(function () {
        Route::prefix('cash')->name('cash.')->controller(CashApiController::class)->group(function () {
            Route::get('/', 'index')->middleware(['scope:bank:read', 'permission:bank.view'])->name('index');
            Route::post('entries', 'store')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.cash.write', 'throttle:60,1'])->name('store');
            Route::post('entries/{cash}/correct', 'correct')->whereUlid('cash')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.cash.write', 'throttle:60,1'])->name('correct');
            Route::post('seal', 'seal')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.cash.write', 'throttle:20,1'])->name('seal');
            Route::get('export', 'export')->middleware(['scope:bank:read', 'permission:bank.view', 'throttle:20,1'])->name('export');
        });
        Route::get('accounts', 'accounts')->middleware(['scope:bank:read', 'permission:bank.view'])->name('accounts.index');
        Route::post('accounts', 'store')->middleware(['scope:bank:write', 'permission:bank.accounts.manage', 'throttle:20,1'])->name('accounts.store');
        Route::get('accounts/{account}/statements', 'statements')->whereUlid('account')->middleware(['scope:bank:read', 'permission:bank.view'])->name('statements.index');
        // As the page, which asks for the password: never for an app. The file for payments has no endpoint at all.
        Route::get('statements/{statement}/file', 'file')->whereUlid('statement')->middleware(['scope:bank:read', 'permission:bank.view', 'throttle:20,1'])->name('statements.file');
        Route::get('accounts/{account}/transactions', 'transactions')->whereUlid('account')->middleware(['scope:bank:read', 'permission:bank.view'])->name('transactions.index');
        Route::post('accounts/{account}/import', 'import')->whereUlid('account')->middleware(['scope:bank:write', 'permission:bank.import', 'throttle:20,1'])->name('accounts.import');
        Route::get('accounts/{account}/proposals', 'proposals')->whereUlid('account')->middleware(['scope:bank:read', 'scope:invoices:read', 'permission:bank.view', 'permission:bank.match', 'throttle:30,1'])->name('proposals.index');
        // Marking expenses paid is an action of expenses too.
        Route::get('accounts/{account}/payout-proposals', 'payoutProposals')->whereUlid('account')->middleware(['scope:bank:read', 'scope:expenses:read', 'permission:bank.view', 'permission:bank.match', 'permission:expenses.approve', 'throttle:30,1'])->name('payout_proposals.index');
        Route::post('transactions/{transaction}/payout', 'payout')->whereUlid('transaction')->middleware(['scope:bank:write', 'scope:expenses:write', 'permission:bank.view', 'permission:bank.match', 'permission:expenses.approve', 'throttle:60,1'])->name('transactions.payout');
        Route::post('transactions/{transaction}/payout/undo', 'undoPayout')->whereUlid('transaction')->middleware(['scope:bank:write', 'scope:expenses:write', 'permission:bank.view', 'permission:bank.match', 'permission:expenses.approve', 'throttle:60,1'])->name('transactions.payout_undo');
        // The module that keeps the invoices of suppliers asks for its own scope as well.
        Route::get('accounts/{account}/supplier-proposals', 'supplierProposals')->whereUlid('account')->middleware(['scope:bank:read', 'permission:bank.view', 'permission:bank.match', 'throttle:30,1'])->name('supplier_proposals.index');
        Route::post('transactions/{transaction}/supplier-invoice', 'paySupplier')->whereUlid('transaction')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.supplier');
        Route::post('transactions/{transaction}/supplier-invoice/undo', 'undoSupplier')->whereUlid('transaction')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.supplier_undo');
        // Booking a payment on an invoice is an action of invoices too: the token needs both scopes.
        Route::post('transactions/{transaction}/match', 'match')->whereUlid('transaction')->middleware(['scope:bank:write', 'scope:invoices:write', 'permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.match');
        Route::post('transactions/{transaction}/ignore', 'ignore')->whereUlid('transaction')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.ignore');
        Route::post('accounts/{account}/match-clear', 'matchClear')->whereUlid('account')->middleware(['scope:bank:write', 'scope:invoices:write', 'permission:bank.view', 'permission:bank.match', 'throttle:20,1'])->name('accounts.match_clear');
        Route::post('transactions/{transaction}/forget', 'forget')->whereUlid('transaction')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('transactions.forget');
        Route::post('transactions/{transaction}/receipts', 'addReceipt')->whereUlid('transaction')->middleware(['scope:bank:write', 'permission:bank.view', 'permission:bank.match', 'throttle:30,1'])->name('receipts.add');
        Route::get('receipts/{receipt}', 'receipt')->whereUlid('receipt')->middleware(['scope:bank:read', 'permission:bank.view', 'throttle:30,1'])->name('receipts.file');
        Route::post('matches/{match}/undo', 'undo')->whereUlid('match')->middleware(['scope:bank:write', 'scope:invoices:write', 'permission:bank.view', 'permission:bank.match', 'throttle:60,1'])->name('matches.undo');
    });

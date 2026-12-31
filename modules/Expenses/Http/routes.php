<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Expenses\Http\ExpenseApiController;
use Modules\Expenses\Http\ExpenseController;
use Modules\Expenses\Http\ExpenseRateController;
use Modules\Expenses\Http\PayeeAccountController;

// Expenses on projects (S-0999). Who may decide depends on the project, so the controller checks it.
Route::middleware(['web', 'auth', 'verified', 'module:expenses'])->prefix('expenses')->name('expenses.')->group(function () {
    Route::controller(ExpenseController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:expenses.view')->name('index');
        Route::post('/', 'store')->middleware(['permission:expenses.submit', 'throttle:60,1'])->name('store');
        Route::post('submit', 'submit')->middleware('permission:expenses.submit')->name('submit');
        Route::get('approvals', 'approvals')->middleware('access:self')->name('approvals.index');
        Route::post('approvals', 'decide')->middleware('access:self')->name('approvals.decide');
        // Paid back to the person: through the company wide right to approve, not the one of a project.
        Route::get('approvals/export', 'export')->middleware(['permission:expenses.approve', 'throttle:20,1'])->name('approvals.export');
        Route::post('approvals/paid-back', 'payBack')->middleware('permission:expenses.approve')->name('approvals.paid_back');
        Route::post('approvals/paid-back/undo', 'undoPayBack')->middleware('permission:expenses.approve')->name('approvals.paid_back.undo');
        // A form with a file is sent as POST.
        Route::post('{expense}', 'update')->whereUlid('expense')->middleware(['permission:expenses.submit', 'throttle:60,1'])->name('update');
        Route::delete('{expense}', 'destroy')->whereUlid('expense')->middleware('permission:expenses.submit')->name('destroy');
        Route::get('{expense}/receipt', 'receipt')->whereUlid('expense')->middleware(['access:self', 'throttle:60,1'])->name('receipt');
    });
    Route::controller(PayeeAccountController::class)->prefix('payee-account')->name('payee.')->middleware('permission:expenses.submit')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::put('/', 'save')->middleware([RequirePassword::class, 'sensitive:payee', 'throttle:20,1'])->name('save');
        Route::delete('/', 'forget')->middleware([RequirePassword::class, 'sensitive:payee'])->name('forget');
    });
    Route::middleware('permission:expenses.types.manage')->prefix('rates')->name('rates.')->controller(ExpenseRateController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('{expense_rate}', 'end')->whereUlid('expense_rate')->name('end');
        Route::delete('{expense_rate}', 'destroy')->whereUlid('expense_rate')->name('destroy');
    });
});

Route::prefix('api/v1/expenses')->name('api.v1.expenses.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:expenses'])
    ->controller(ExpenseApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware(['scope:expenses:read', 'permission:expenses.view'])->name('index');
        Route::post('/', 'store')->middleware(['scope:expenses:write', 'permission:expenses.submit', 'throttle:60,1'])->name('store');
        Route::post('submit', 'submit')->middleware(['scope:expenses:write', 'permission:expenses.submit'])->name('submit');
        Route::get('approvals', 'approvals')->middleware('scope:expenses:read')->name('approvals.index');
        Route::post('approvals', 'decide')->middleware('scope:expenses:write')->name('approvals.decide');
        Route::get('approved', 'approved')->middleware(['scope:expenses:read', 'permission:expenses.approve'])->name('approved.index');
        Route::get('approved/export', 'export')->middleware(['scope:expenses:read', 'permission:expenses.approve', 'throttle:20,1'])->name('approved.export');
        Route::post('paid-back', 'payBack')->middleware(['scope:expenses:write', 'permission:expenses.approve'])->name('paid_back');
        Route::post('paid-back/undo', 'undoPayBack')->middleware(['scope:expenses:write', 'permission:expenses.approve'])->name('paid_back.undo');
        Route::put('payee-account', [PayeeAccountController::class, 'apiSave'])->middleware(['scope:expenses:write', 'permission:expenses.submit', 'throttle:20,1'])->name('payee.save');
        Route::delete('payee-account', [PayeeAccountController::class, 'apiForget'])->middleware(['scope:expenses:write', 'permission:expenses.submit'])->name('payee.forget');
        Route::get('rates', 'rates')->middleware(['scope:expenses:read', 'permission:expenses.submit'])->name('rates.index');
        Route::post('rates', 'storeRate')->middleware(['scope:expenses:write', 'permission:expenses.types.manage'])->name('rates.store');
        Route::put('rates/{expense_rate}', 'endRate')->whereUlid('expense_rate')->middleware(['scope:expenses:write', 'permission:expenses.types.manage'])->name('rates.end');
        Route::delete('rates/{expense_rate}', 'destroyRate')->whereUlid('expense_rate')->middleware(['scope:expenses:write', 'permission:expenses.types.manage'])->name('rates.destroy');
        Route::post('{expense}', 'update')->whereUlid('expense')->middleware(['scope:expenses:write', 'permission:expenses.submit', 'throttle:60,1'])->name('update');
        Route::delete('{expense}', 'destroy')->whereUlid('expense')->middleware(['scope:expenses:write', 'permission:expenses.submit'])->name('destroy');
        Route::get('{expense}/receipt', 'receipt')->whereUlid('expense')->middleware(['scope:expenses:read', 'throttle:60,1'])->name('receipt');
    });

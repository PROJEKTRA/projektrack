<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Expenses\Http\ExpenseApiController;
use Modules\Expenses\Http\ExpenseController;
use Modules\Expenses\Http\ExpenseRateController;

// Expenses on projects (S-0999). Who may decide depends on the project, so the controller checks it.
Route::middleware(['web', 'auth', 'verified', 'module:expenses'])->prefix('expenses')->name('expenses.')->group(function () {
    Route::controller(ExpenseController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:expenses.view')->name('index');
        Route::post('/', 'store')->middleware(['permission:expenses.submit', 'throttle:60,1'])->name('store');
        Route::post('submit', 'submit')->middleware('permission:expenses.submit')->name('submit');
        Route::get('approvals', 'approvals')->middleware('access:self')->name('approvals.index');
        Route::post('approvals', 'decide')->middleware('access:self')->name('approvals.decide');
        // A form with a file is sent as POST.
        Route::post('{expense}', 'update')->whereUlid('expense')->middleware(['permission:expenses.submit', 'throttle:60,1'])->name('update');
        Route::delete('{expense}', 'destroy')->whereUlid('expense')->middleware('permission:expenses.submit')->name('destroy');
        Route::get('{expense}/receipt', 'receipt')->whereUlid('expense')->middleware(['access:self', 'throttle:60,1'])->name('receipt');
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
        Route::get('rates', 'rates')->middleware(['scope:expenses:read', 'permission:expenses.submit'])->name('rates.index');
        Route::post('rates', 'storeRate')->middleware(['scope:expenses:write', 'permission:expenses.types.manage'])->name('rates.store');
        Route::put('rates/{expense_rate}', 'endRate')->whereUlid('expense_rate')->middleware(['scope:expenses:write', 'permission:expenses.types.manage'])->name('rates.end');
        Route::delete('rates/{expense_rate}', 'destroyRate')->whereUlid('expense_rate')->middleware(['scope:expenses:write', 'permission:expenses.types.manage'])->name('rates.destroy');
        Route::post('{expense}', 'update')->whereUlid('expense')->middleware(['scope:expenses:write', 'permission:expenses.submit', 'throttle:60,1'])->name('update');
        Route::delete('{expense}', 'destroy')->whereUlid('expense')->middleware(['scope:expenses:write', 'permission:expenses.submit'])->name('destroy');
        Route::get('{expense}/receipt', 'receipt')->whereUlid('expense')->middleware(['scope:expenses:read', 'throttle:60,1'])->name('receipt');
    });

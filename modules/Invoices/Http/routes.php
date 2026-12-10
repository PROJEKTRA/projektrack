<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Invoices\Http\InvoiceApiController;
use Modules\Invoices\Http\InvoiceController;

// Invoices (S-0961 to S-0966).
Route::middleware(['web', 'auth', 'verified', 'module:invoices', 'permission:invoices.view'])->prefix('invoices')->name('invoices.')->controller(InvoiceController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('permission:invoices.create')->name('store');
    Route::post('from-time', 'fromTime')->middleware('permission:invoices.create')->name('from_time');
    Route::post('from-report', 'fromReport')->middleware(['permission:invoices.create', 'throttle:30,1'])->name('from_report');
    Route::get('design-sample', 'sample')->middleware('throttle:20,1')->name('sample');
    Route::prefix('{invoice}')->whereUlid('invoice')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::put('/', 'update')->middleware('permission:invoices.create')->name('update');
        Route::delete('/', 'discard')->middleware('permission:invoices.create')->name('discard');
        Route::get('pdf', 'pdf')->middleware('throttle:60,1')->name('pdf');
        Route::get('confirm', 'confirm')->middleware(RequirePassword::class)->name('confirm');
        Route::get('xml', 'xml')->middleware('throttle:60,1')->name('xml');
        Route::get('docx', 'docx')->middleware('throttle:60,1')->name('docx');
        Route::post('finalize', 'finalize')->middleware(['permission:invoices.finalize', RequirePassword::class])->name('finalize');
        Route::post('cancel', 'cancel')->middleware(['permission:invoices.cancel', RequirePassword::class])->name('cancel');
        Route::post('credit', 'credit')->middleware(['permission:invoices.cancel', RequirePassword::class])->name('credit');
        Route::post('copy', 'copy')->middleware(['permission:invoices.create', 'throttle:30,1'])->name('copy');
        // Cancels and makes a new draft: both rights and a fresh password.
        Route::post('correct', 'correct')->middleware(['permission:invoices.cancel', 'permission:invoices.create', RequirePassword::class])->name('correct');
        Route::put('currency', 'currency')->middleware('permission:invoices.create')->name('currency');
        Route::put('tax-case', 'taxCase')->middleware('permission:invoices.tax_override')->name('tax_case');
        Route::post('payments', 'pay')->middleware('permission:invoices.payments.record')->name('pay');
        Route::post('send', 'send')->middleware(['permission:invoices.finalize', 'throttle:20,1'])->name('send');
        Route::put('fiscal-reference', 'fiscal')->middleware(['permission:invoices.finalize', RequirePassword::class])->name('fiscal');
    });
});

Route::prefix('api/v1/invoices')->name('api.v1.invoices.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:invoices', 'permission:invoices.view'])
    ->controller(InvoiceApiController::class)
    ->group(function () {
        Route::post('from-report', 'fromReport')->middleware(['scope:invoices:write', 'permission:invoices.create'])->name('from_report');
        Route::get('{invoice}/docx', 'docx')->whereUlid('invoice')->middleware(['scope:invoices:read', 'throttle:60,1'])->name('docx');
    });

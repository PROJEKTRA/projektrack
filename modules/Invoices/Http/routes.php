<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Invoices\Http\AccountingController;
use Modules\Invoices\Http\InvoiceApiController;
use Modules\Invoices\Http\InvoiceController;
use Modules\Invoices\Http\InvoiceDesignController;
use Modules\Invoices\Http\RecurringInvoiceApiController;
use Modules\Invoices\Http\RecurringInvoiceController;
use Modules\Invoices\Http\SalesTaxController;

// Invoices (S-0961 to S-0966).
Route::middleware(['web', 'auth', 'verified', 'module:invoices', 'permission:invoices.view'])->prefix('invoices')->name('invoices.')->controller(InvoiceController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::get('export', 'export')->middleware('throttle:10,1')->name('export');
    Route::post('/', 'store')->middleware('permission:invoices.create')->name('store');
    Route::post('from-time', 'fromTime')->middleware('permission:invoices.create')->name('from_time');
    Route::post('from-report', 'fromReport')->middleware(['permission:invoices.create', 'throttle:30,1'])->name('from_report');
    Route::get('design-sample', 'sample')->middleware('throttle:20,1')->name('sample');
    Route::prefix('{invoice}')->whereUlid('invoice')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::put('/', 'update')->middleware('permission:invoices.create')->name('update');
        Route::delete('/', 'discard')->middleware('permission:invoices.create')->name('discard');
        Route::get('pdf', 'pdf')->middleware('throttle:60,1')->name('pdf');
        Route::get('draft-preview', 'draftPreview')->middleware(['permission:invoices.create', 'throttle:20,1'])->name('draft_preview');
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
        Route::put('second-currency', 'secondCurrency')->middleware('permission:invoices.create')->name('second_currency');
        Route::post('tax-out', 'taxOut')->middleware('permission:invoices.create')->name('tax_out');
        Route::put('references', 'references')->middleware('permission:invoices.create')->name('references');
        Route::put('fields', 'fields')->middleware('permission:invoices.create')->name('fields');
        Route::put('texts', 'texts')->middleware('permission:invoices.create')->name('texts');
        Route::put('note', 'note')->middleware('permission:invoices.create')->name('note');
        Route::put('discount', 'discount')->middleware('permission:invoices.create')->name('discount');
        Route::post('expenses', 'addExpenses')->middleware('permission:invoices.create')->name('expenses.store');
        Route::delete('expenses/{expense}', 'removeExpense')->whereUlid('expense')->middleware('permission:invoices.create')->name('expenses.destroy');
        Route::put('tax-case', 'taxCase')->middleware('permission:invoices.tax_override')->name('tax_case');
        Route::post('payments', 'pay')->middleware('permission:invoices.payments.record')->name('pay');
        Route::post('send', 'send')->middleware(['permission:invoices.finalize', 'throttle:20,1'])->name('send');
        Route::post('deliveries/{delivery}/retry', 'retry')->whereUlid('delivery')->middleware(['permission:invoices.finalize', 'throttle:20,1'])->name('retry');
        Route::put('fiscal-reference', 'fiscal')->middleware(['permission:invoices.finalize', RequirePassword::class])->name('fiscal');
    });
});

// The look of the document and the own fields (BL-067, BL-068): the rights of the settings.
Route::middleware(['web', 'auth', 'verified', 'module:invoices', 'permission:invoices.view', 'permission:core.settings.manage', RequirePassword::class])->prefix('invoices/design')->name('invoices.design.')->controller(InvoiceDesignController::class)->group(function () {
    Route::get('/', 'edit')->name('edit');
    Route::put('/', 'update')->middleware('throttle:30,1')->name('update');
});
Route::prefix('api/v1/invoices/design')->name('api.v1.invoices.design.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:invoices', 'permission:invoices.view', 'permission:core.settings.manage'])
    ->controller(InvoiceDesignController::class)
    ->group(function () {
        Route::get('/', 'apiShow')->middleware('scope:invoices:read')->name('edit');
        // The texts reach every invoice: the scope of the settings, not of writing invoices.
        Route::put('/', 'apiUpdate')->middleware(['scope:core:admin', 'throttle:30,1'])->name('update');
    });

// For bookkeeping (PRD-US-03, PRD-US-05) and the rates of US sales tax (PRD-US-02).
Route::middleware(['web', 'auth', 'verified', 'module:invoices', 'permission:invoices.view'])->prefix('invoices')->name('invoices.')->group(function () {
    Route::controller(AccountingController::class)->prefix('accounting')->name('accounting.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
        Route::get('statement', 'statement')->middleware('throttle:60,1')->name('statement');
    });
    Route::controller(SalesTaxController::class)->prefix('sales-tax')->name('sales_tax.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::middleware('permission:invoices.sales_tax.manage')->group(function () {
            Route::post('/', 'store')->name('store');
            Route::put('{rate}', 'end')->whereUlid('rate')->name('end');
            Route::delete('{rate}', 'destroy')->whereUlid('rate')->name('destroy');
        });
    });
});

Route::prefix('api/v1/invoices')->name('api.v1.invoices.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:invoices', 'permission:invoices.view'])
    ->group(function () {
        Route::middleware('scope:invoices:read')->controller(AccountingController::class)->prefix('accounting')->name('accounting.')->group(function () {
            Route::get('entries', 'apiEntries')->name('entries');
            Route::get('statement', 'apiStatement')->name('statement');
            Route::get('sales-tax', 'apiSalesTax')->name('sales_tax');
        });
        Route::controller(SalesTaxController::class)->prefix('sales-tax')->name('sales_tax.')->group(function () {
            Route::get('/', 'apiIndex')->middleware('scope:invoices:read')->name('index');
            Route::post('/', 'apiStore')->middleware(['scope:invoices:write', 'permission:invoices.sales_tax.manage'])->name('store');
            Route::put('{rate}', 'apiEnd')->whereUlid('rate')->middleware(['scope:invoices:write', 'permission:invoices.sales_tax.manage'])->name('end');
        });
    });

// Recurring invoices make drafts only; issuing stays with a person (PRD-INV-01).
Route::middleware(['web', 'auth', 'verified', 'module:invoices', 'permission:invoices.view'])->prefix('invoices/recurring')->name('invoices.recurring.')->controller(RecurringInvoiceController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('permission:invoices.create')->name('store');
    Route::put('{plan}', 'update')->whereUlid('plan')->middleware('permission:invoices.create')->name('update');
    Route::delete('{plan}', 'destroy')->whereUlid('plan')->middleware('permission:invoices.create')->name('destroy');
});

Route::prefix('api/v1/invoices/recurring')->name('api.v1.invoices.recurring.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:invoices', 'permission:invoices.view'])
    ->controller(RecurringInvoiceApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('scope:invoices:read')->name('index');
        Route::middleware(['scope:invoices:write', 'permission:invoices.create'])->group(function () {
            Route::post('/', 'store')->name('store');
            Route::put('{plan}', 'update')->whereUlid('plan')->name('update');
            Route::delete('{plan}', 'destroy')->whereUlid('plan')->name('destroy');
        });
    });

// The life cycle of the screen over the API (BL-075), with the permissions and throttles of
// the web routes. Three scopes: reading, changing drafts and payments, issuing. The scope
// invoices:issue stands for the fresh password the screen asks before a document is issued,
// cancelled, credited, corrected, given a fiscal reference or sent.
Route::prefix('api/v1/invoices')->name('api.v1.invoices.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:invoices', 'permission:invoices.view'])
    ->controller(InvoiceApiController::class)
    ->group(function () {
        Route::middleware('scope:invoices:read')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('export', 'export')->middleware('throttle:10,1')->name('export');
            Route::get('{invoice}', 'show')->whereUlid('invoice')->middleware('throttle:60,1')->name('show');
            Route::get('{invoice}/expenses', 'expenses')->whereUlid('invoice')->middleware(['permission:invoices.create', 'scope:expenses:read'])->name('expenses.index');
            Route::get('{invoice}/preview', 'preview')->whereUlid('invoice')->middleware('throttle:60,1')->name('preview');
            Route::get('{invoice}/pdf', 'pdf')->whereUlid('invoice')->middleware('throttle:60,1')->name('pdf');
            Route::get('{invoice}/draft-preview', 'draftPreview')->whereUlid('invoice')->middleware(['permission:invoices.create', 'throttle:20,1'])->name('draft_preview');
            Route::get('{invoice}/docx', 'docx')->whereUlid('invoice')->middleware('throttle:60,1')->name('docx');
        });
        Route::middleware('scope:invoices:write')->group(function () {
            Route::post('/', 'store')->middleware('permission:invoices.create')->name('store');
            Route::post('from-time', 'fromTime')->middleware('permission:invoices.create')->name('from_time');
            Route::post('from-report', 'fromReport')->middleware(['permission:invoices.create', 'throttle:30,1'])->name('from_report');
            Route::put('{invoice}', 'update')->whereUlid('invoice')->middleware('permission:invoices.create')->name('update');
            Route::delete('{invoice}', 'discard')->whereUlid('invoice')->middleware('permission:invoices.create')->name('discard');
            Route::post('{invoice}/copy', 'copy')->whereUlid('invoice')->middleware(['permission:invoices.create', 'throttle:30,1'])->name('copy');
            Route::put('{invoice}/currency', 'currency')->whereUlid('invoice')->middleware('permission:invoices.create')->name('currency');
            Route::put('{invoice}/second-currency', 'secondCurrency')->whereUlid('invoice')->middleware('permission:invoices.create')->name('second_currency');
            Route::post('{invoice}/tax-out', 'taxOut')->whereUlid('invoice')->middleware('permission:invoices.create')->name('tax_out');
            Route::put('{invoice}/references', 'references')->whereUlid('invoice')->middleware('permission:invoices.create')->name('references');
            Route::put('{invoice}/texts', 'texts')->whereUlid('invoice')->middleware('permission:invoices.create')->name('texts');
            Route::put('{invoice}/note', 'note')->whereUlid('invoice')->middleware('permission:invoices.create')->name('note');
            Route::put('{invoice}/discount', 'discount')->whereUlid('invoice')->middleware('permission:invoices.create')->name('discount');
            Route::put('{invoice}/fields', 'fields')->whereUlid('invoice')->middleware('permission:invoices.create')->name('fields');
            Route::post('{invoice}/expenses', 'addExpenses')->whereUlid('invoice')->middleware('permission:invoices.create')->name('expenses.store');
            Route::delete('{invoice}/expenses/{expense}', 'removeExpense')->whereUlid('invoice')->whereUlid('expense')->middleware('permission:invoices.create')->name('expenses.destroy');
            Route::post('{invoice}/payments', 'pay')->whereUlid('invoice')->middleware('permission:invoices.payments.record')->name('pay');
            Route::put('{invoice}/tax-case', 'taxCase')->whereUlid('invoice')->middleware('permission:invoices.tax_override')->name('tax_case');
        });
        Route::middleware('scope:invoices:issue')->group(function () {
            Route::post('{invoice}/finalize', 'finalize')->whereUlid('invoice')->middleware('permission:invoices.finalize')->name('finalize');
            Route::post('{invoice}/cancel', 'cancel')->whereUlid('invoice')->middleware('permission:invoices.cancel')->name('cancel');
            Route::post('{invoice}/credit', 'credit')->whereUlid('invoice')->middleware('permission:invoices.cancel')->name('credit');
            // Cancels and makes a new draft: both rights.
            Route::post('{invoice}/correct', 'correct')->whereUlid('invoice')->middleware(['permission:invoices.cancel', 'permission:invoices.create'])->name('correct');
            Route::put('{invoice}/fiscal-reference', 'fiscal')->whereUlid('invoice')->middleware('permission:invoices.finalize')->name('fiscal');
            Route::post('{invoice}/send', 'send')->whereUlid('invoice')->middleware(['permission:invoices.finalize', 'throttle:20,1'])->name('send');
            Route::post('{invoice}/deliveries/{delivery}/retry', 'retry')->whereUlid(['invoice', 'delivery'])->middleware(['permission:invoices.finalize', 'throttle:20,1'])->name('retry');
        });
    });

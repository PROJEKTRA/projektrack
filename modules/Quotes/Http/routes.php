<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\RequireGivenConfirmation;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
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
        Route::put('look', 'look')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('look');
        Route::get('pdf', 'pdf')->middleware('throttle:60,1')->name('pdf');
        // The limit has a name of its own, so typing does not use up the limits of other actions (S-1703).
        Route::post('draft-preview', 'livePreview')->middleware(['permission:quotes.create', 'throttle:60,1,quote-live-preview', KeepFlash::class])->name('live_preview');
        // Files that go out with it (S-1835).
        Route::post('attachments', 'attach')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('attachments.store');
        Route::put('attachments', 'orderFiles')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('attachments.order');
        Route::get('attachments/{file}', 'attachment')->whereUlid('file')->middleware('throttle:60,1')->name('attachments.show');
        Route::delete('attachments/{file}', 'detach')->whereUlid('file')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('attachments.destroy');
        Route::post('confirmation', 'confirm')->middleware(['permission:quotes.convert', 'throttle:20,1'])->name('confirm');
        Route::get('confirmation/pdf', 'confirmationPdf')->middleware('throttle:60,1')->name('confirmation_pdf');
        Route::post('delivery-notes', 'deliver')->middleware(['permission:quotes.convert', 'throttle:20,1'])->name('deliver');
        Route::get('delivery-notes/{note}/pdf', 'deliveryPdf')->whereUlid('note')->middleware('throttle:60,1')->name('delivery_pdf');
        Route::post('delivery-notes/{note}/cancel', 'cancelDelivery')->whereUlid('note')->middleware(['permission:quotes.convert', 'throttle:20,1'])->name('delivery_cancel');
        Route::get('docx', 'docx')->middleware('throttle:60,1')->name('docx');
        Route::get('costing', 'costing')->middleware(['permission:rates.view_cost', 'throttle:60,1'])->name('costing');
        Route::post('costing', 'readCosting')->middleware(['permission:quotes.create', 'permission:rates.view_cost', 'throttle:30,1'])->name('costing.read');
        Route::post('duplicate', 'duplicate')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('duplicate');
        Route::post('send', 'send')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('send');
        // The yes of a second person from an amount on (S-1890). An app never gives it: the page asks for the person.
        Route::post('looks', 'askLook')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('looks.ask');
        Route::post('looks/{look}', 'decideLook')->whereUlid('look')->middleware(['permission:quotes.approve', RequirePassword::class, RequireGivenConfirmation::class, 'throttle:60,1'])->name('looks.decide');
        Route::post('link', 'link')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('link');
        Route::delete('links', 'endLinks')->middleware('permission:quotes.send')->name('links.end');
        Route::post('decision', 'decide')->middleware('permission:quotes.send')->name('decide');
        Route::post('project', 'project')->middleware(['permission:quotes.convert', 'permission:projects.create', 'throttle:20,1'])->name('project');
        Route::post('accept-invoice', 'acceptInvoice')->middleware(['permission:quotes.send', 'permission:quotes.convert', 'permission:invoices.create', 'throttle:20,1'])->name('accept_invoice');
        Route::post('down-payment', 'downPayment')->middleware(['permission:quotes.convert', 'permission:invoices.create', 'throttle:20,1'])->name('down_payment');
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
            Route::get('{quote}/attachments', 'files')->whereUlid('quote')->name('attachments.index');
            Route::get('{quote}/attachments/{file}', 'attachment')->whereUlid('quote')->whereUlid('file')->middleware('throttle:60,1')->name('attachments.show');
            Route::get('{quote}/pdf', 'pdf')->whereUlid('quote')->middleware('throttle:60,1')->name('pdf');
            Route::get('{quote}/confirmation/pdf', 'confirmationPdf')->whereUlid('quote')->middleware('throttle:60,1')->name('confirmation_pdf');
            Route::get('{quote}/delivery-notes/{note}/pdf', 'deliveryPdf')->whereUlid('quote')->whereUlid('note')->middleware('throttle:60,1')->name('delivery_pdf');
            Route::get('{quote}/delivery-notes', 'deliveries')->whereUlid('quote')->middleware('throttle:60,1')->name('deliveries');
            Route::get('{quote}/docx', 'docx')->whereUlid('quote')->middleware('throttle:60,1')->name('docx');
            Route::get('{quote}/costing', 'costing')->whereUlid('quote')->middleware(['scope:rates:read', 'permission:rates.view_cost', 'throttle:60,1'])->name('costing');
        });
        Route::middleware('scope:quotes:write')->group(function () {
            Route::post('/', 'store')->middleware('permission:quotes.create')->name('store');
            Route::put('{quote}', 'update')->whereUlid('quote')->middleware('permission:quotes.create')->name('update');
            Route::put('{quote}/look', 'look')->whereUlid('quote')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('look');
            Route::post('{quote}/attachments', 'attach')->whereUlid('quote')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('attachments.store');
            Route::put('{quote}/attachments', 'orderFiles')->whereUlid('quote')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('attachments.order');
            Route::delete('{quote}/attachments/{file}', 'detach')->whereUlid('quote')->whereUlid('file')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('attachments.destroy');
            Route::delete('{quote}', 'discard')->whereUlid('quote')->middleware('permission:quotes.create')->name('discard');
            Route::post('{quote}/draft-preview', 'livePreview')->whereUlid('quote')->middleware(['permission:quotes.create', 'throttle:60,1,quote-live-preview'])->name('live_preview');
            Route::post('{quote}/costing', 'readCosting')->whereUlid('quote')->middleware(['scope:rates:read', 'permission:quotes.create', 'permission:rates.view_cost', 'throttle:30,1'])->name('costing.read');
            Route::post('{quote}/duplicate', 'duplicate')->whereUlid('quote')->middleware(['permission:quotes.create', 'throttle:60,1'])->name('duplicate');
            Route::post('{quote}/send', 'send')->whereUlid('quote')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('send');
            Route::post('{quote}/looks', 'askLook')->whereUlid('quote')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('looks.ask');
            Route::post('{quote}/looks/{look}', 'decideLook')->whereUlid('quote')->whereUlid('look')->middleware(['permission:quotes.approve', 'throttle:60,1'])->name('looks.decide');
            Route::post('{quote}/link', 'link')->whereUlid('quote')->middleware(['permission:quotes.send', 'throttle:20,1'])->name('link');
            Route::delete('{quote}/links', 'endLinks')->whereUlid('quote')->middleware('permission:quotes.send')->name('links.end');
            Route::post('{quote}/delivery-notes', 'deliver')->whereUlid('quote')->middleware(['permission:quotes.convert', 'throttle:20,1'])->name('deliver');
            Route::post('{quote}/delivery-notes/{note}/cancel', 'cancelDelivery')->whereUlid('quote')->whereUlid('note')->middleware(['permission:quotes.convert', 'throttle:20,1'])->name('delivery_cancel');
            Route::post('{quote}/confirmation', 'confirm')->whereUlid('quote')->middleware(['permission:quotes.convert', 'throttle:20,1'])->name('confirm');
            Route::post('{quote}/decision', 'decide')->whereUlid('quote')->middleware('permission:quotes.send')->name('decide');
            Route::post('{quote}/accept-invoice', 'acceptInvoice')->whereUlid('quote')->middleware(['scope:invoices:write', 'permission:quotes.send', 'permission:quotes.convert', 'permission:invoices.create', 'throttle:20,1'])->name('accept_invoice');
            Route::post('{quote}/down-payment', 'downPayment')->whereUlid('quote')->middleware(['scope:invoices:write', 'permission:quotes.convert', 'permission:invoices.create', 'throttle:20,1'])->name('down_payment');
            Route::post('{quote}/invoice', 'invoice')->whereUlid('quote')->middleware(['scope:invoices:write', 'permission:quotes.convert', 'permission:invoices.create', 'throttle:20,1'])->name('invoice');
            Route::post('{quote}/project', 'project')->whereUlid('quote')->middleware(['scope:projects:write', 'scope:rates:write', 'permission:quotes.convert', 'permission:projects.create', 'throttle:20,1'])->name('project');
        });
    });

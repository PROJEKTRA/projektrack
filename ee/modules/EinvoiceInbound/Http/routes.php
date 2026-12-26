<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\EinvoiceInbound\Http\IncomingInvoiceApiController;
use Modules\EinvoiceInbound\Http\IncomingInvoiceController;
use Modules\EinvoiceInbound\Http\MailboxController;

// E-invoices of suppliers (PRD-INV-14).
Route::middleware(['web', 'auth', 'verified', 'module:einvoice_inbound', 'permission:einvoice_inbound.view'])->prefix('incoming-invoices')->name('einvoice_inbound.')->controller(IncomingInvoiceController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware(['permission:einvoice_inbound.receive', 'throttle:30,1'])->name('store');
    Route::post('manual', 'enter')->middleware(['permission:einvoice_inbound.receive', 'throttle:30,1'])->name('enter');
    Route::post('paid', 'markPaid')->middleware(['permission:einvoice_inbound.assign', 'throttle:30,1'])->name('mark_paid');
    Route::post('{invoice}/paid/undo', 'undoPaid')->whereUlid('invoice')->middleware(['permission:einvoice_inbound.assign', 'throttle:60,1'])->name('undo_paid');
    Route::get('{invoice}', 'show')->whereUlid('invoice')->name('show');
    Route::get('{invoice}/original', 'original')->whereUlid('invoice')->middleware('throttle:60,1')->name('original');
    Route::put('{invoice}/allocations', 'assign')->whereUlid('invoice')->middleware('permission:einvoice_inbound.assign')->name('assign');
    Route::put('{invoice}/same-cost', 'sameCost')->whereUlid('invoice')->middleware(['permission:einvoice_inbound.assign', 'throttle:60,1'])->name('same_cost');
    Route::post('{invoice}/reject', 'reject')->whereUlid('invoice')->middleware('permission:einvoice_inbound.assign')->name('reject');
});

// The mailbox holds a password: only after a fresh confirmation of who it is.
Route::middleware(['web', 'auth', 'verified', 'module:einvoice_inbound', 'permission:einvoice_inbound.mailbox.manage', RequirePassword::class])->prefix('incoming-invoices/mailbox')->name('einvoice_inbound.mailbox')->controller(MailboxController::class)->group(function () {
    Route::get('/', 'show');
    Route::put('/', 'save')->middleware(['sensitive:mailbox', 'throttle:10,1'])->name('.save');
    Route::delete('/', 'remove')->middleware('sensitive:mailbox')->name('.remove');
});

Route::prefix('api/v1/incoming-invoices')->name('api.v1.einvoice_inbound.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:einvoice_inbound', 'permission:einvoice_inbound.view'])
    ->controller(IncomingInvoiceApiController::class)
    ->group(function () {
        Route::middleware('scope:einvoice_inbound:read')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{invoice}', 'show')->whereUlid('invoice')->name('show');
            Route::get('{invoice}/original', 'original')->whereUlid('invoice')->middleware('throttle:60,1')->name('original');
            Route::get('mailbox', 'mailbox')->middleware('permission:einvoice_inbound.mailbox.manage')->name('mailbox');
        });
        Route::middleware('scope:einvoice_inbound:write')->group(function () {
            Route::post('/', 'store')->middleware(['permission:einvoice_inbound.receive', 'throttle:30,1'])->name('store');
            Route::post('manual', 'enter')->middleware(['permission:einvoice_inbound.receive', 'throttle:30,1'])->name('enter');
            Route::post('paid', 'markPaid')->middleware(['permission:einvoice_inbound.assign', 'throttle:30,1'])->name('mark_paid');
            Route::post('{invoice}/paid/undo', 'undoPaid')->whereUlid('invoice')->middleware(['permission:einvoice_inbound.assign', 'throttle:60,1'])->name('undo_paid');
            Route::put('{invoice}/allocations', 'assign')->whereUlid('invoice')->middleware('permission:einvoice_inbound.assign')->name('assign');
            Route::put('{invoice}/same-cost', 'sameCost')->whereUlid('invoice')->middleware(['permission:einvoice_inbound.assign', 'throttle:60,1'])->name('same_cost');
            Route::post('{invoice}/reject', 'reject')->whereUlid('invoice')->middleware('permission:einvoice_inbound.assign')->name('reject');
        });
    });

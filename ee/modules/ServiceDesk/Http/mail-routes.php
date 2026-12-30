<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\ServiceDesk\Http\MailboxesController;
use Modules\ServiceDesk\Http\MailsApiController;
use Modules\ServiceDesk\Http\MailsController;

// Mailboxes hold passwords: only after a fresh confirmation of who it is (S-1976).
Route::middleware(['web', 'auth', 'verified', 'module:servicedesk', 'permission:servicedesk.mailboxes.manage', RequirePassword::class])->prefix('service-desk/settings/mailboxes')->name('service_desk.mailboxes.')->controller(MailboxesController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/', 'store')->middleware('sensitive:mailbox')->name('store');
        Route::post('test', 'test')->middleware('sensitive:mailbox')->name('test');
        Route::put('{mailbox}', 'update')->whereUlid('mailbox')->middleware('sensitive:mailbox')->name('update');
        Route::post('{mailbox}/test-mail', 'send')->whereUlid('mailbox')->name('send');
    });
    Route::delete('{mailbox}', 'destroy')->whereUlid('mailbox')->middleware('sensitive:mailbox')->name('destroy');
});

// Mails that wait for a person (S-1977).
Route::middleware(['web', 'auth', 'verified', 'module:servicedesk', 'permission:servicedesk.agent'])->prefix('service-desk/mails')->name('service_desk.mails.')->controller(MailsController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::delete('group', 'group')->name('group');
    Route::delete('blocks/{block}', 'unblock')->whereUlid('block')->name('unblock');
    Route::prefix('{mail}')->whereUlid('mail')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::get('files/{file}', 'file')->whereUlid('file')->name('files.show');
        Route::post('request', 'request')->name('request');
        Route::post('message', 'message')->name('message');
        Route::post('spam', 'spam')->name('spam');
        Route::post('block', 'block')->name('block');
    });
});

Route::post('service-desk/requests/{item}/mails/confirm', [MailsController::class, 'confirm'])->whereUlid('item')->middleware(['web', 'auth', 'verified', 'module:servicedesk', 'permission:servicedesk.reply_public'])->name('service_desk.mails.confirm');

Route::prefix('api/v1/service-desk')->name('api.v1.service_desk.')->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:servicedesk'])->controller(MailsApiController::class)->group(function () {
    Route::get('mailboxes', 'mailboxes')->middleware(['scope:servicedesk:read', 'permission:servicedesk.mailboxes.manage'])->name('mailboxes');
    Route::post('requests/{item}/mails/confirm', 'confirm')->whereUlid('item')->middleware(['scope:servicedesk:write', 'permission:servicedesk.reply_public'])->name('mails.confirm');
    Route::middleware('permission:servicedesk.agent')->prefix('mails')->name('mails.')->group(function () {
        Route::middleware('scope:servicedesk:read')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('blocks', 'blocks')->name('blocks');
            Route::get('{mail}', 'show')->whereUlid('mail')->name('show');
            Route::get('{mail}/files/{file}', 'file')->whereUlid(['mail', 'file'])->name('files.show');
        });
        Route::middleware('scope:servicedesk:write')->group(function () {
            Route::delete('group', 'group')->name('group');
            Route::delete('blocks/{block}', 'unblock')->whereUlid('block')->name('unblock');
            Route::post('{mail}/request', 'request')->whereUlid('mail')->name('request');
            Route::post('{mail}/message', 'message')->whereUlid('mail')->name('message');
            Route::post('{mail}/spam', 'spam')->whereUlid('mail')->name('spam');
            Route::post('{mail}/block', 'block')->whereUlid('mail')->name('block');
        });
    });
});

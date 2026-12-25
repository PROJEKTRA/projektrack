<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Licensing\Http\CheckoutController;
use Modules\Licensing\Http\OrderController;

// Bought online without an account (PRD-LIC-09); 404 while nothing is sold online.
Route::middleware(['web', 'module:licensing', 'access:public'])->prefix('licensing/buy')->name('licensing.buy.')->controller(CheckoutController::class)->group(function () {
    Route::get('/', 'create')->middleware('throttle:60,1')->name('create');
    Route::post('/', 'store')->middleware('throttle:10,1')->name('store');
    Route::get('{secret}', 'show')->where('secret', '[A-Za-z0-9]{43}')->middleware('throttle:60,1')->name('show');
});
// The merchant of record calls here; its signature is the key.
Route::post('licensing/payments', [CheckoutController::class, 'message'])->middleware(['throttle:120,1', 'module:licensing', 'access:public'])->name('licensing.payments');

// Plans and orders (S-0973, S-0975), behind a fresh password.
Route::middleware(['web', 'auth', 'verified', 'module:licensing', 'permission:licensing.view', RequirePassword::class])->prefix('licensing')->name('licensing.')->controller(OrderController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('plans', 'plan')->middleware('permission:licensing.plans.manage')->name('plan');
    Route::post('orders', 'store')->middleware('permission:licensing.subscriptions.manage')->name('store');
    Route::get('orders/{order}', 'show')->whereUlid('order')->name('show');
    Route::get('orders/{order}/payload', 'payload')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('payload');
    Route::post('plans/{plan}/retire', 'retire')->whereUlid('plan')->middleware('permission:licensing.plans.manage')->name('retire');
    Route::post('plans/{plan}/prices', 'prices')->whereUlid('plan')->middleware('permission:licensing.plans.manage')->name('prices');
    Route::post('orders/{order}/cancel', 'cancel')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('cancel');
    Route::post('orders/{order}/invoice', 'invoiceAgain')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('invoice');
    Route::post('orders/{order}/license', 'enter')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('enter');
    Route::post('orders/{order}/seats', 'seats')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('seats');
    Route::post('orders/{order}/renewal', 'renew')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('renew');
    Route::post('orders/{order}/renews', 'renews')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('renews');
    Route::post('orders/{order}/checked', 'checked')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('checked');
    Route::delete('orders/{order}/change', 'withdraw')->whereUlid('order')->middleware('permission:licensing.subscriptions.manage')->name('withdraw');
});

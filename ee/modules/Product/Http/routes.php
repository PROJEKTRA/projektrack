<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Product\Http\ProductApiController;
use Modules\Product\Http\ProductController;

/*
 * E19: the pages and the endpoints of a product. Each action is one method for both. What a person may not know of
 * answers 404, asked in the controllers (Access); the right for the company stands at the route.
 */
$manage = 'permission:product.manage';

Route::middleware(['web', 'auth', 'verified', 'module:product', 'permission:product.view'])->prefix('products')->name('product.')->group(function () use ($manage) {
    Route::controller(ProductController::class)->group(function () use ($manage) {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware($manage)->name('store');
        Route::get('{product}', 'overview')->whereUlid('product')->name('show');
        Route::put('{product}', 'update')->whereUlid('product')->middleware($manage)->name('update');
        Route::put('{product}/projects', 'projects')->whereUlid('product')->middleware($manage)->name('projects');
        Route::put('{product}/closed', 'close')->whereUlid('product')->middleware($manage)->name('close');
    });
});

Route::prefix('api/v1/products')->name('api.v1.product.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:product', 'permission:product.view'])
    ->group(function () use ($manage) {
        Route::controller(ProductApiController::class)->group(function () use ($manage) {
            Route::middleware('scope:product:read')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::get('{product}', 'overview')->whereUlid('product')->name('show');
            });
            Route::middleware(['scope:product:write', $manage])->group(function () {
                Route::post('/', 'store')->name('store');
                Route::put('{product}', 'update')->whereUlid('product')->name('update');
                Route::put('{product}/projects', 'projects')->whereUlid('product')->name('projects');
                Route::put('{product}/closed', 'close')->whereUlid('product')->name('close');
            });
        });
    });

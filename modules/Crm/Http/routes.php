<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Crm\Http\CertificateController;
use Modules\Crm\Http\CompanyApiController;
use Modules\Crm\Http\CompanyController;
use Modules\Crm\Http\CompanyImportController;
use Modules\Crm\Http\CompanyLogoController;
use Modules\Crm\Http\HistoryController;
use Modules\Crm\Http\ProspectController;
use Modules\Crm\Http\VatCheckController;

// Customers (S-0939). Served only where the module is switched on.
Route::middleware(['web', 'auth', 'verified', 'module:crm', 'permission:crm.view'])
    ->prefix('crm/companies')
    ->name('crm.companies.')
    ->controller(CompanyController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('{company}', 'show')->whereUlid('company')->name('show');
        Route::post('/', 'store')->middleware(['permission:crm.manage', 'throttle:60,1'])->name('store');
        // Clients from a CSV file (S-1753), for who may create one.
        Route::post('import', [CompanyImportController::class, 'store'])->middleware(['permission:crm.manage', 'permission:crm.tax_profile.manage', 'throttle:20,1'])->name('import');
        Route::put('{company}', 'update')->whereUlid('company')->middleware(['permission:crm.manage', 'throttle:60,1'])->name('update');
        // Asked while somebody types (S-1791).
        Route::post('tax-case', 'taxCase')->middleware(['permission:crm.tax_profile.manage', 'throttle:120,1,client-tax-case', KeepFlash::class])->name('tax_case');
        // A prospect whose data would be erased (GS-02).
        Route::prefix('{company}/prospect')->whereUlid('company')->name('prospect.')->controller(ProspectController::class)->group(function () {
            Route::post('keep', 'keep')->middleware(['permission:crm.manage', 'throttle:30,1'])->name('keep');
            Route::delete('/', 'destroy')->middleware(['permission:crm.manage', 'sensitive:prospect_erasure', 'throttle:30,1'])->name('destroy');
        });
        // S-1799: one question to a public register for one click.
        Route::get('{company}/history', [HistoryController::class, 'show'])->whereUlid('company')->name('history');
        Route::post('{company}/vat-check', [VatCheckController::class, 'store'])->whereUlid('company')->middleware(['permission:crm.tax_profile.manage', 'throttle:20,1,vat-check'])->name('vat_check');
        // The logo of a customer.
        Route::prefix('{company}/logo')->whereUlid('company')->name('logo.')->controller(CompanyLogoController::class)->group(function () {
            Route::get('/', 'show')->middleware('throttle:120,1')->name('show');
            Route::post('/', 'store')->middleware(['permission:crm.manage', 'throttle:30,1'])->name('store');
            Route::delete('/', 'destroy')->middleware(['permission:crm.manage', 'throttle:30,1'])->name('destroy');
        });
        // Sales tax exemption certificates (PRD-US-02).
        Route::prefix('{company}/certificates')->whereUlid('company')->name('certificates.')->controller(CertificateController::class)->group(function () {
            Route::post('/', 'store')->middleware(['permission:crm.tax_profile.manage', 'throttle:30,1'])->name('store');
            Route::delete('{certificate}', 'destroy')->whereUlid('certificate')->middleware('permission:crm.tax_profile.manage')->name('destroy');
            Route::get('{certificate}/file', 'file')->whereUlid('certificate')->middleware('throttle:60,1')->name('file');
        });
    });

Route::prefix('api/v1/crm/companies')
    ->name('api.v1.crm.companies.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:crm', 'permission:crm.view'])
    ->controller(CompanyApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('scope:crm:read')->name('index');
        Route::get('{company}', 'show')->whereUlid('company')->middleware('scope:crm:read')->name('show');
        Route::post('/', 'store')->middleware(['scope:crm:write', 'permission:crm.manage'])->name('store');
        Route::post('import', [CompanyImportController::class, 'apiStore'])->middleware(['scope:crm:write', 'permission:crm.manage', 'permission:crm.tax_profile.manage', 'throttle:20,1'])->name('import');
        Route::put('{company}', 'update')->whereUlid('company')->middleware(['scope:crm:write', 'permission:crm.manage'])->name('update');
        Route::post('tax-case', [CompanyController::class, 'apiTaxCase'])->middleware(['scope:crm:read', 'permission:crm.tax_profile.manage', 'throttle:120,1,client-tax-case'])->name('tax_case');
        Route::get('{company}/history', [HistoryController::class, 'apiShow'])->whereUlid('company')->middleware('scope:crm:read')->name('history');
        Route::get('{company}/vat-checks', [VatCheckController::class, 'apiIndex'])->whereUlid('company')->middleware('scope:crm:read')->name('vat_checks');
        Route::prefix('{company}/prospect')->whereUlid('company')->name('prospect.')->controller(ProspectController::class)->group(function () {
            Route::post('keep', 'apiKeep')->middleware(['scope:crm:write', 'permission:crm.manage', 'throttle:30,1'])->name('keep');
            Route::delete('/', 'apiDestroy')->middleware(['scope:crm:write', 'permission:crm.manage', 'throttle:30,1'])->name('destroy');
        });
        Route::prefix('{company}/logo')->whereUlid('company')->name('logo.')->controller(CompanyLogoController::class)->group(function () {
            Route::get('/', 'apiShow')->middleware(['scope:crm:read', 'throttle:120,1'])->name('show');
            Route::post('/', 'apiStore')->middleware(['scope:crm:write', 'permission:crm.manage', 'throttle:30,1'])->name('store');
            Route::delete('/', 'apiDestroy')->middleware(['scope:crm:write', 'permission:crm.manage'])->name('destroy');
        });
        Route::prefix('{company}/certificates')->whereUlid('company')->name('certificates.')->controller(CertificateController::class)->group(function () {
            Route::get('/', 'apiIndex')->middleware('scope:crm:read')->name('index');
            Route::post('/', 'apiStore')->middleware(['scope:crm:write', 'permission:crm.tax_profile.manage', 'throttle:30,1'])->name('store');
            Route::delete('{certificate}', 'apiDestroy')->whereUlid('certificate')->middleware(['scope:crm:write', 'permission:crm.tax_profile.manage'])->name('destroy');
            Route::get('{certificate}/file', 'apiFile')->whereUlid('certificate')->middleware(['scope:crm:read', 'throttle:60,1'])->name('file');
        });
    });

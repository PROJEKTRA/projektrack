<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Controlling\Domain\Reports;
use Modules\Controlling\Http\ReportController;

// S-2049: the fixed reports; each asks for the rights of its figures.
Route::middleware(['web', 'auth', 'verified', 'module:controlling', 'permission:controlling.view,anywhere'])->prefix('controlling/reports')->name('controlling.reports.')->group(function () {
    Route::get('', [ReportController::class, 'index'])->name('index');
    Route::get('{report}/file', [ReportController::class, 'file'])->whereIn('report', Reports::KEYS)->name('file');
});

Route::prefix('api/v1/controlling/reports')->name('api.v1.controlling.reports.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:controlling', 'scope:controlling:read', 'permission:controlling.view,anywhere'])
    ->group(function () {
        Route::get('', [ReportController::class, 'apiIndex'])->name('index');
        Route::get('{report}', [ReportController::class, 'show'])->whereIn('report', Reports::KEYS)->name('show');
        Route::get('{report}/file', [ReportController::class, 'apiFile'])->whereIn('report', Reports::KEYS)->name('file');
    });

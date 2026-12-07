<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Support\Facades\Route;
use Modules\ServiceReports\Http\ReportController;

// Service reports (S-0953). Project leads see and generate those of their projects:
// the query holds the right, not the route.
Route::middleware(['web', 'auth', 'verified', 'module:service_reports', 'access:self'])->prefix('service-reports')->name('service_reports.')->controller(ReportController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
    // The link of the list: checks the rights and redirects to a fresh signed link, so it never expires with the page.
    Route::get('{report}/download/{format}', 'download')->whereUlid('report')->whereIn('format', ['pdf', 'docx', 'xlsx', 'csv'])->middleware('throttle:60,1')->name('download');
    // Downloads only through signed links that expire and are bound to one user (S-0954).
    Route::get('{report}/pdf', 'pdf')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('pdf');
    Route::get('{report}/xlsx', 'xlsx')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('xlsx');
    Route::get('{report}/docx', 'docx')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('docx');
    Route::get('{report}/csv', 'csv')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('csv');
});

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
use Modules\ServiceReports\Http\ReportApiController;
use Modules\ServiceReports\Http\ReportController;
use Modules\ServiceReports\Http\ReportTemplateController;

// Service reports (S-0953). Project leads see and generate those of their projects:
// the query holds the right, not the route.
Route::middleware(['web', 'auth', 'verified', 'module:service_reports', 'access:self'])->prefix('service-reports')->name('service_reports.')->controller(ReportController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
    // The report of the "new report" dialog before it is made (S-1703); the limit has a name of its own.
    Route::post('draft-preview', 'livePreview')->middleware(['permission:service_reports.generate,anywhere', 'throttle:60,1,report-live-preview', KeepFlash::class])->name('live_preview');
    // Each report checks its project.
    Route::post('batch', 'batch')->middleware(['permission:service_reports.generate,anywhere', 'throttle:10,1'])->name('batch');
    Route::get('batch.zip', 'batchZip')->middleware(['permission:service_reports.view,anywhere', 'throttle:10,1'])->name('batch_zip');
    // Who would get which report of a period, and the send (S-1837); the right counts in the projects of each report.
    Route::get('mails', 'mails')->middleware(['permission:service_reports.send,anywhere', 'throttle:60,1,report-mails'])->name('mails');
    Route::post('send', 'send')->middleware(['permission:service_reports.send,anywhere', 'throttle:10,1,report-send'])->name('send');
    // Approval and versions (S-0957): the project lead of the project or a role with service_reports.approve;
    // the approval asks for the password again, as the finalization of an invoice does.
    Route::post('{report}/approve', 'approve')->whereUlid('report')->middleware(['throttle:30,1', RequirePassword::class, RequireGivenConfirmation::class])->name('approve');
    Route::post('{report}/versions', 'version')->whereUlid('report')->middleware('throttle:30,1')->name('version');
    // The link of the list: checks the rights and redirects to a fresh signed link, so it never expires with the page.
    Route::get('{report}/figures', 'figures')->whereUlid('report')->middleware('throttle:60,1')->name('figures');
    Route::get('{report}/download/{format}', 'download')->whereUlid('report')->whereIn('format', ['pdf', 'docx', 'xlsx', 'csv'])->middleware('throttle:60,1')->name('download');
    // Downloads only through signed links that expire and are bound to one user (S-0954).
    Route::get('{report}/pdf', 'pdf')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('pdf');
    Route::get('{report}/xlsx', 'xlsx')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('xlsx');
    Route::get('{report}/docx', 'docx')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('docx');
    Route::get('{report}/csv', 'csv')->whereUlid('report')->middleware(['throttle:60,1', 'signed'])->name('csv');
});

// Own DOCX templates (S-1850): what they say reaches every customer, so they need the same right and fresh password as the look of documents.
Route::middleware(['web', 'auth', 'verified', 'module:service_reports', 'permission:service_reports.view,anywhere', 'permission:core.settings.manage', RequirePassword::class])->prefix('service-reports/templates')->name('service_reports.templates.')->controller(ReportTemplateController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
    Route::get('starter/{locale}', 'starter')->where('locale', '[A-Za-z0-9-]{2,20}')->middleware('throttle:30,1')->name('starter');
    Route::get('{template}/sample', 'sample')->whereUlid('template')->middleware('throttle:30,1')->name('sample');
    Route::delete('{template}', 'destroy')->whereUlid('template')->name('destroy');
});

Route::prefix('api/v1/service-reports/templates')->name('api.v1.service_reports.templates.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:service_reports', 'permission:service_reports.view,anywhere', 'permission:core.settings.manage'])
    ->controller(ReportTemplateController::class)
    ->group(function () {
        Route::middleware('scope:service_reports:read')->group(function () {
            Route::get('/', 'apiIndex')->name('index');
            Route::get('starter/{locale}', 'apiStarter')->where('locale', '[A-Za-z0-9-]{2,20}')->middleware('throttle:30,1')->name('starter');
            Route::get('{template}/sample', 'apiSample')->whereUlid('template')->middleware('throttle:30,1')->name('sample');
        });
        Route::middleware('scope:core:admin')->group(function () {
            Route::post('/', 'apiStore')->middleware('throttle:20,1')->name('store');
            Route::delete('{template}', 'apiDestroy')->whereUlid('template')->name('destroy');
        });
    });

Route::prefix('api/v1/service-reports')->name('api.v1.service_reports.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:service_reports', 'scope:service_reports:write'])
    ->controller(ReportApiController::class)
    ->group(function () {
        Route::post('/', 'store')->middleware('throttle:30,1')->name('store');
        // It shows what is in the report, so a token also needs to read.
        Route::post('draft-preview', 'livePreview')->middleware(['scope:service_reports:read', 'permission:service_reports.generate,anywhere', 'throttle:60,1,report-live-preview'])->name('live_preview');
        Route::post('batch', 'batch')->middleware(['permission:service_reports.generate,anywhere', 'throttle:10,1'])->name('batch');
        Route::post('send', 'send')->middleware(['permission:service_reports.send,anywhere', 'throttle:10,1,report-send'])->name('send');
        // The look of the reports of a customer (S-1840); the right counts in its projects.
        Route::put('looks/{company}', 'keepLook')->whereUlid('company')->middleware('permission:service_reports.generate,anywhere')->name('looks.update');
        Route::post('{report}/approve', 'approve')->whereUlid('report')->name('approve');
        Route::post('{report}/versions', 'version')->whereUlid('report')->middleware('throttle:30,1')->name('version');
    });

// Reading needs its own scope; a write token does not read.
Route::prefix('api/v1/service-reports')->name('api.v1.service_reports.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:service_reports', 'scope:service_reports:read'])
    ->controller(ReportApiController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('mails', 'mails')->middleware(['permission:service_reports.send,anywhere', 'throttle:60,1,report-mails'])->name('mails');
        Route::get('deliveries', 'deliveries')->middleware('permission:service_reports.send,anywhere')->name('deliveries');
        Route::get('looks/{company}', 'look')->whereUlid('company')->middleware('permission:service_reports.generate,anywhere')->name('looks.show');
        Route::get('{report}/figures', 'figures')->whereUlid('report')->name('figures');
        Route::get('{report}/download/{format}', 'download')->whereUlid('report')->whereIn('format', ['pdf', 'docx', 'xlsx', 'csv'])->middleware('throttle:60,1')->name('download');
        Route::get('batch.zip', 'batchZip')->middleware(['permission:service_reports.view,anywhere', 'throttle:10,1'])->name('batch_zip');
    });

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Absences\Http\AbsenceApiController;
use Modules\Absences\Http\AbsenceController;
use Modules\Absences\Http\AllowanceController;
use Modules\Absences\Http\OvertimeController;
use Modules\Absences\Http\UsualTimesApiController;
use Modules\Absences\Http\UsualTimesController;
use Modules\Absences\Http\WorkingTimeApiController;
use Modules\Absences\Http\WorkingTimeController;

// Absence calendar (S-0998). The controller checks the right to decide.
Route::middleware(['web', 'auth', 'verified', 'module:absences'])->prefix('absences')->name('absences.')->group(function () {
    Route::controller(AbsenceController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:absences.request')->name('index');
        Route::post('/', 'store')->middleware(['permission:absences.request', 'throttle:60,1'])->name('store');
        Route::get('team', 'team')->middleware('permission:absences.request')->name('team');
        Route::get('approvals', 'approvals')->middleware('access:self')->name('approvals.index');
        Route::post('approvals', 'decide')->middleware('access:self')->name('approvals.decide');
        Route::post('{absence}/cancel', 'cancel')->whereUlid('absence')->middleware('access:self')->name('cancel');
        Route::post('{absence}/end-deputy', 'endDeputy')->whereUlid('absence')->middleware('access:self')->name('end_deputy');
    });
    // Own hours; those of others and every change need absences.manage (PRD-TIME-12).
    Route::controller(WorkingTimeController::class)->prefix('working-time')->name('working_time.')->group(function () {
        Route::get('/', 'index')->middleware(['permission:absences.request', 'throttle:60,1'])->name('index');
        Route::put('{person}', 'update')->whereUlid('person')->middleware('permission:absences.manage')->name('update');
        Route::post('{person}/preview', 'preview')->whereUlid('person')->middleware(['permission:absences.manage', 'throttle:60,1'])->name('preview');
        Route::post('{person}/adjustments', 'adjust')->whereUlid('person')->middleware('permission:absences.manage')->name('adjust');
    });
    // What counts for everybody: a step of the setup (S-1788).
    Route::middleware(['permission:core.settings.manage', RequirePassword::class])->controller(UsualTimesController::class)->prefix('usual')->name('usual.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::put('region', 'region')->name('region');
        Route::put('week', 'week')->name('week');
        Route::delete('weeks/{week}', 'destroy')->whereUlid('week')->name('weeks.destroy');
    });
    // Overtime of the law, for payroll (PRD-US-06).
    Route::middleware('permission:absences.manage')->controller(OvertimeController::class)->prefix('overtime')->name('overtime.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
        Route::put('{person}', 'update')->whereUlid('person')->name('update');
    });
    Route::middleware('permission:absences.manage')->controller(AllowanceController::class)->group(function () {
        Route::get('manage', 'index')->name('manage');
        Route::post('carry-over', 'carry')->name('carry');
        Route::put('people/{person}', 'update')->whereUlid('person')->name('people.update');
        Route::post('company-days', 'storeDay')->name('company_days.store');
        Route::delete('company-days/{company_day}', 'destroyDay')->whereUlid('company_day')->name('company_days.destroy');
    });
});

Route::prefix('api/v1/absences')->name('api.v1.absences.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:absences'])
    ->controller(AbsenceApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware(['scope:absences:read', 'permission:absences.request'])->name('index');
        Route::post('/', 'store')->middleware(['scope:absences:write', 'permission:absences.request', 'throttle:60,1'])->name('store');
        Route::get('team', 'team')->middleware(['scope:absences:read', 'permission:absences.request'])->name('team');
        Route::get('conflicts', 'conflicts')->middleware(['scope:absences:read', 'permission:absences.request'])->name('conflicts');
        Route::get('approvals', 'approvals')->middleware('scope:absences:read')->name('approvals.index');
        Route::post('approvals', 'decide')->middleware('scope:absences:write')->name('approvals.decide');
        Route::post('{absence}/cancel', 'cancel')->whereUlid('absence')->middleware('scope:absences:write')->name('cancel');
        Route::post('{absence}/end-deputy', 'endDeputy')->whereUlid('absence')->middleware('scope:absences:write')->name('end_deputy');
        Route::get('people', 'people')->middleware(['scope:absences:read', 'permission:absences.manage'])->name('people.index');
        Route::put('people/{person}', 'updatePerson')->whereUlid('person')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('people.update');
        Route::get('carry-over', 'carryPreview')->middleware(['scope:absences:read', 'permission:absences.manage'])->name('carry.preview');
        Route::post('carry-over', 'carry')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('carry');
        Route::get('company-days', 'companyDays')->middleware(['scope:absences:read', 'permission:absences.manage'])->name('company_days.index');
        Route::post('company-days', 'storeDay')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('company_days.store');
        Route::delete('company-days/{company_day}', 'destroyDay')->whereUlid('company_day')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('company_days.destroy');
    });

Route::prefix('api/v1/absences/working-time')->name('api.v1.absences.working_time.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:absences'])
    ->controller(WorkingTimeApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware(['scope:absences:read', 'permission:absences.request'])->name('index');
        Route::get('department', 'department')->middleware(['scope:absences:read', 'permission:absences.manage'])->name('department');
        Route::put('{person}', 'update')->whereUlid('person')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('update');
        Route::post('{person}/preview', 'preview')->whereUlid('person')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('preview');
        Route::post('{person}/adjustments', 'adjust')->whereUlid('person')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('adjust');
    });

Route::prefix('api/v1/absences/usual')->name('api.v1.absences.usual.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:absences', 'permission:core.settings.manage'])
    ->controller(UsualTimesApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware('scope:absences:read')->name('index');
        Route::put('region', 'region')->middleware('scope:core:admin')->name('region');
        Route::put('week', 'week')->middleware('scope:core:admin')->name('week');
        Route::delete('weeks/{week}', 'destroy')->whereUlid('week')->middleware('scope:core:admin')->name('weeks.destroy');
    });

Route::prefix('api/v1/absences/overtime')->name('api.v1.absences.overtime.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:absences', 'permission:absences.manage'])
    ->controller(OvertimeController::class)
    ->group(function () {
        Route::get('/', 'apiIndex')->middleware('scope:absences:read')->name('index');
        Route::get('export', 'apiExport')->middleware(['scope:absences:read', 'throttle:20,1'])->name('export');
        Route::put('{person}', 'apiUpdate')->whereUlid('person')->middleware('scope:absences:write')->name('update');
    });

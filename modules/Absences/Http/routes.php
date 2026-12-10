<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Absences\Http\AbsenceApiController;
use Modules\Absences\Http\AbsenceController;
use Modules\Absences\Http\AllowanceController;

// Absence calendar (S-0998). Project leads decide in their teams only: the query holds the right, not the route.
Route::middleware(['web', 'auth', 'verified', 'module:absences'])->prefix('absences')->name('absences.')->group(function () {
    Route::controller(AbsenceController::class)->group(function () {
        Route::get('/', 'index')->middleware('permission:absences.request')->name('index');
        Route::post('/', 'store')->middleware(['permission:absences.request', 'throttle:60,1'])->name('store');
        Route::get('team', 'team')->middleware('permission:absences.request')->name('team');
        Route::get('approvals', 'approvals')->middleware('access:self')->name('approvals.index');
        Route::post('approvals', 'decide')->middleware('access:self')->name('approvals.decide');
        Route::post('{absence}/cancel', 'cancel')->whereUlid('absence')->middleware('access:self')->name('cancel');
    });
    Route::middleware('permission:absences.manage')->controller(AllowanceController::class)->group(function () {
        Route::get('manage', 'index')->name('manage');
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
        Route::get('approvals', 'approvals')->middleware('scope:absences:read')->name('approvals.index');
        Route::post('approvals', 'decide')->middleware('scope:absences:write')->name('approvals.decide');
        Route::post('{absence}/cancel', 'cancel')->whereUlid('absence')->middleware('scope:absences:write')->name('cancel');
        Route::get('people', 'people')->middleware(['scope:absences:read', 'permission:absences.manage'])->name('people.index');
        Route::put('people/{person}', 'updatePerson')->whereUlid('person')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('people.update');
        Route::get('company-days', 'companyDays')->middleware(['scope:absences:read', 'permission:absences.manage'])->name('company_days.index');
        Route::post('company-days', 'storeDay')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('company_days.store');
        Route::delete('company-days/{company_day}', 'destroyDay')->whereUlid('company_day')->middleware(['scope:absences:write', 'permission:absences.manage'])->name('company_days.destroy');
    });

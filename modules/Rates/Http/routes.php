<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Rates\Http\RateApiController;
use Modules\Rates\Http\RateController;
use Modules\Rates\Http\SurchargeController;
use Modules\Rates\Http\WorkRoleController;

// Contribution margin (S-0950): costs only with their own permission.
Route::middleware(['web', 'auth', 'verified', 'module:rates', 'permission:rates.view_cost', 'permission:rates.view_sales'])->prefix('rates')->name('rates.')->controller(RateController::class)->group(function () {
    Route::get('margin', 'margin')->name('margin');
    Route::post('margin/value', 'valueMissing')->middleware(['permission:rates.manage', 'throttle:20,1'])->name('value');
});

// Hourly rates (S-0950).
Route::middleware(['web', 'auth', 'verified', 'module:rates', 'permission:rates.manage', 'permission:rates.view_sales'])->prefix('rates')->name('rates.')->controller(RateController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
    Route::post('job-roles', 'jobRole')->name('job_role');
    Route::put('job-roles/{role}', 'updateJobRole')->whereUlid('role')->middleware('throttle:60,1')->name('update_job_role');
    Route::post('job-roles/assign', 'assign')->name('assign');
    Route::post('job-roles/{assignment}/end', 'endRole')->whereUlid('assignment')->name('end_role');
    Route::post('project-roles', 'projectRole')->middleware('throttle:60,1')->name('project_role');
    Route::delete('project-roles/{assignment}', 'removeProjectRole')->whereUlid('assignment')->name('remove_project_role');
    Route::post('exchange', 'exchange')->middleware('throttle:60,1')->name('exchange');
    Route::post('{rule}/end', 'end')->whereUlid('rule')->name('end');
});

// The overview of the work roles and their deletion (S-1746), with the rights of managing them.
Route::middleware(['web', 'auth', 'verified', 'module:rates', 'permission:rates.manage', 'permission:rates.view_sales'])->prefix('rates')->name('rates.')->controller(WorkRoleController::class)->group(function () {
    Route::get('job-roles', 'index')->name('roles');
    Route::delete('job-roles/{role}', 'destroy')->whereUlid('role')->middleware('throttle:60,1')->name('delete_job_role');
});

// Surcharges for weekends, holidays, night and on-call work (PRD-RATE-05).
Route::middleware(['web', 'auth', 'verified', 'module:rates', 'permission:rates.manage', 'permission:rates.view_sales'])->prefix('rates/surcharges')->name('rates.surcharges.')->controller(SurchargeController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
    Route::post('{surcharge}/end', 'end')->whereUlid('surcharge')->name('end');
});

// The rate of one entry before its approval (BL-038), with its own permission; a sales rate, so also the right to see them.
Route::middleware(['web', 'auth', 'verified', 'module:rates', 'permission:rates.override_entry', 'permission:rates.view_sales'])->prefix('rates')->name('rates.')->controller(RateController::class)->group(function () {
    Route::post('entries/{entry}', 'entryRate')->whereUlid('entry')->middleware('throttle:60,1')->name('entry_rate');
});

Route::prefix('api/v1/rates')->name('api.v1.rates.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:rates'])
    ->controller(RateApiController::class)
    ->group(function () {
        Route::get('rules', 'rules')->middleware(['scope:rates:read', 'permission:rates.manage', 'permission:rates.view_sales'])->name('rules.index');
        Route::get('exchange', 'exchangeRates')->middleware(['scope:rates:read', 'permission:rates.manage', 'permission:rates.view_sales'])->name('exchange.index');
        Route::post('exchange', 'addExchangeRate')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales', 'throttle:60,1'])->name('exchange.store');
        Route::post('rules', 'addRule')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales', 'throttle:60,1'])->name('rules.store');
        Route::post('rules/{rule}/end', 'endRule')->whereUlid('rule')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales'])->name('rules.end');
        Route::post('margin/value', 'valueMissing')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_cost', 'permission:rates.view_sales', 'throttle:20,1'])->name('value');
        Route::get('margin', 'margin')->middleware(['scope:rates:read', 'permission:rates.view_cost', 'permission:rates.view_sales'])->name('margin');
        Route::get('job-roles', 'jobRoles')->middleware(['scope:rates:read', 'permission:rates.manage', 'permission:rates.view_sales'])->name('job_roles.index');
        Route::delete('job-roles/{role}', 'deleteJobRole')->whereUlid('role')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales', 'throttle:60,1'])->name('job_roles.destroy');
        Route::post('job-roles', 'addJobRole')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales', 'throttle:60,1'])->name('job_roles.store');
        Route::put('job-roles/{role}', 'updateJobRole')->whereUlid('role')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales', 'throttle:60,1'])->name('job_roles.update');
        Route::get('surcharges', 'surcharges')->middleware(['scope:rates:read', 'permission:rates.manage', 'permission:rates.view_sales'])->name('surcharges.index');
        Route::post('surcharges', 'addSurcharge')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales'])->name('surcharges.store');
        Route::post('surcharges/{surcharge}/end', 'endSurcharge')->whereUlid('surcharge')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales'])->name('surcharges.end');
        Route::post('entries/{entry}', 'entryRate')->whereUlid('entry')->middleware(['scope:rates:write', 'permission:rates.override_entry', 'permission:rates.view_sales'])->name('entry_rate');
        Route::get('project-roles', 'projectRoles')->middleware(['scope:rates:read', 'permission:rates.manage', 'permission:rates.view_sales'])->name('project_roles.index');
        Route::post('project-roles', 'addProjectRole')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales'])->name('project_roles.store');
        Route::delete('project-roles/{assignment}', 'removeProjectRole')->whereUlid('assignment')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales'])->name('project_roles.destroy');
        Route::post('job-roles/assign', 'assign')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales'])->name('assign');
        Route::post('job-roles/{assignment}/end', 'endRole')->whereUlid('assignment')->middleware(['scope:rates:write', 'permission:rates.manage', 'permission:rates.view_sales'])->name('end_role');
    });

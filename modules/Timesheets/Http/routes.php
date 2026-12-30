<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;
use Modules\Timesheets\Http\ApprovalController;
use Modules\Timesheets\Http\OfflineController;
use Modules\Timesheets\Http\PeriodController;
use Modules\Timesheets\Http\PrivacyController;
use Modules\Timesheets\Http\RecurringBookingApiController;
use Modules\Timesheets\Http\RecurringBookingController;
use Modules\Timesheets\Http\TimerController;
use Modules\Timesheets\Http\TimesheetApiController;
use Modules\Timesheets\Http\TimesheetController;
use Modules\Timesheets\Http\UtilizationController;

// Time tracking (S-0944 to S-0948).
Route::middleware(['web', 'auth', 'verified', 'module:timesheets'])->prefix('timesheets')->name('timesheets.')->group(function () {
    Route::get('/', [TimesheetController::class, 'index'])->middleware('permission:timesheets.view')->name('index');
    Route::get('day', [TimesheetController::class, 'day'])->middleware('permission:timesheets.view')->name('day');
    Route::get('calendar', [TimesheetController::class, 'calendar'])->middleware('permission:timesheets.view')->name('calendar');
    // S-1919: the own utilization.
    Route::get('utilization', [UtilizationController::class, 'index'])->middleware('permission:timesheets.view')->name('utilization');
    // S-2036: who may see teams is asked in the controller, a department's lead needs no right.
    Route::get('utilization/teams', [UtilizationController::class, 'teams'])->middleware('permission:timesheets.view')->name('utilization.teams');
    Route::put('utilization/targets', [UtilizationController::class, 'aim'])->middleware(['permission:core.settings.manage', RequirePassword::class, 'sensitive:settings'])->name('utilization.aim');
    // S-2037: who sees figures of people.
    Route::get('privacy', [PrivacyController::class, 'index'])->middleware('permission:timesheets.view')->name('privacy');
    Route::put('privacy', [PrivacyController::class, 'update'])->middleware(['permission:core.settings.manage', RequirePassword::class, 'sensitive:settings'])->name('privacy.update');
    // Time without a network (PRD-TIME-04).
    Route::middleware('permission:timesheets.book')->prefix('offline')->name('offline.')->controller(OfflineController::class)->group(function () {
        Route::get('/', 'page')->name('page');
        Route::get('worker', 'worker')->name('worker');
        Route::get('manifest', 'manifest')->name('manifest');
        Route::post('/', 'store')->middleware('throttle:240,1')->name('store');
    });
    Route::put('cells', [TimesheetController::class, 'book'])->middleware(['permission:timesheets.book', 'throttle:240,1'])->name('book');
    Route::get('tasks', [TimesheetController::class, 'tasks'])->middleware(['permission:timesheets.book', 'throttle:120,1'])->name('tasks');
    Route::post('improve', [TimesheetController::class, 'improve'])->middleware(['permission:timesheets.book', 'throttle:30,1', KeepFlash::class])->name('improve');
    Route::post('timer', [TimerController::class, 'start'])->middleware(['permission:timesheets.book', 'throttle:60,1'])->name('timer.start');
    Route::post('timer/stop', [TimerController::class, 'stop'])->middleware('permission:timesheets.book')->name('timer.stop');
    Route::delete('timer', [TimerController::class, 'discard'])->middleware('permission:timesheets.book')->name('timer.discard');
    // Recurring bookings are the person's own (PRD-TIME-07).
    Route::middleware('permission:timesheets.book')->prefix('recurring')->name('recurring.')->controller(RecurringBookingController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('throttle:60,1')->name('store');
        Route::post('answers', 'answer')->middleware('throttle:60,1')->name('answer');
        Route::delete('{rule}', 'destroy')->whereUlid('rule')->name('destroy');
    });
    Route::post('submit', [TimesheetController::class, 'submit'])->middleware('permission:timesheets.book')->name('submit');

    // Project leads approve in their projects only: the query holds the right, not the route.
    Route::get('approvals', [ApprovalController::class, 'index'])->middleware('access:self')->name('approvals.index');
    Route::post('approvals', [ApprovalController::class, 'decide'])->middleware('access:self')->name('approvals.decide');

    Route::post('entries/{entry}/corrections', [PeriodController::class, 'correct'])->whereUlid('entry')->middleware('permission:timesheets.correct')->name('correct');
    Route::get('periods', [PeriodController::class, 'index'])->middleware('permission:timesheets.lock_period')->name('periods.index');
    Route::post('periods', [PeriodController::class, 'update'])->middleware('permission:timesheets.lock_period')->name('periods.update');
});

Route::prefix('api/v1/timesheets')->name('api.v1.timesheets.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:timesheets'])
    ->controller(TimesheetApiController::class)
    ->group(function () {
        Route::get('utilization', [UtilizationController::class, 'show'])->middleware(['scope:timesheets:read', 'permission:timesheets.view'])->name('utilization');
        Route::get('utilization/teams', [UtilizationController::class, 'showTeams'])->middleware(['scope:timesheets:read', 'permission:timesheets.view'])->name('utilization.teams');
        Route::get('utilization/looks', [UtilizationController::class, 'looks'])->middleware(['scope:timesheets:read', 'permission:timesheets.view'])->name('utilization.looks');
        Route::put('utilization/targets', [UtilizationController::class, 'saveTarget'])->middleware(['scope:core:admin', 'permission:core.settings.manage'])->name('utilization.aim');
        Route::get('privacy', [PrivacyController::class, 'show'])->middleware(['scope:timesheets:read', 'permission:timesheets.view'])->name('privacy');
        Route::put('privacy', [PrivacyController::class, 'save'])->middleware(['scope:core:admin', 'permission:core.settings.manage'])->name('privacy.update');
        Route::get('entries', 'index')->middleware(['scope:timesheets:read', 'permission:timesheets.view'])->name('index');
        Route::put('entries', 'book')->middleware(['scope:timesheets:write', 'permission:timesheets.book'])->name('book');
        Route::post('captured', 'capture')->middleware(['scope:timesheets:write', 'permission:timesheets.book'])->name('capture');
        Route::get('hints', 'hints')->middleware(['scope:timesheets:read', 'permission:timesheets.book'])->name('hints');
        Route::post('improve', 'improve')->middleware(['scope:timesheets:write', 'permission:timesheets.book', 'throttle:30,1'])->name('improve');
        Route::post('timer', 'startTimer')->middleware(['scope:timesheets:write', 'permission:timesheets.book', 'throttle:60,1'])->name('timer.start');
        Route::delete('timer', 'discardTimer')->middleware(['scope:timesheets:write', 'permission:timesheets.book'])->name('timer.discard');
        Route::post('submissions', 'submit')->middleware(['scope:timesheets:write', 'permission:timesheets.book'])->name('submit');
        // Project leads decide in their projects only: the query holds the right, as on the page.
        Route::get('approvals', 'approvals')->middleware(['scope:timesheets:approve', 'access:self'])->name('approvals');
        Route::post('approvals', 'decide')->middleware(['scope:timesheets:approve', 'access:self'])->name('decide');
        Route::post('timer/stop', 'stopTimer')->middleware(['scope:timesheets:write', 'permission:timesheets.book'])->name('timer.stop');
        Route::post('entries/{entry}/corrections', 'correct')->whereUlid('entry')->middleware(['scope:timesheets:approve', 'permission:timesheets.correct'])->name('correct');
        Route::get('periods', 'month')->middleware(['scope:timesheets:approve', 'permission:timesheets.lock_period'])->name('periods.index');
        Route::post('periods', 'lock')->middleware(['scope:timesheets:approve', 'permission:timesheets.lock_period'])->name('periods.update');
    });

Route::prefix('api/v1/timesheets/recurring')->name('api.v1.timesheets.recurring.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:timesheets'])
    ->controller(RecurringBookingApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware(['scope:timesheets:read', 'permission:timesheets.view'])->name('index');
        Route::middleware(['scope:timesheets:write', 'permission:timesheets.book'])->group(function () {
            Route::post('/', 'store')->name('store');
            Route::post('answers', 'answer')->name('answer');
            Route::delete('{rule}', 'destroy')->whereUlid('rule')->name('destroy');
        });
    });

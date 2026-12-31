<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Work\Http\BoardController;
use Modules\Work\Http\FieldController;
use Modules\Work\Http\IssueController;
use Modules\Work\Http\SearchController;
use Modules\Work\Http\SettingsController;
use Modules\Work\Http\WorkApiController;

// Tasks (PRD 5.9). What a person may do depends on the project of the task, so
// the controllers ask Access; only the types belong to the whole company.
Route::middleware(['web', 'auth', 'verified', 'module:work', 'access:self'])->prefix('tasks')->name('work.')->group(function () {
    Route::controller(SettingsController::class)->group(function () {
        Route::middleware('permission:work.issue_types.manage')->prefix('types')->name('types.')->group(function () {
            Route::get('/', 'types')->name('index');
            Route::post('/', 'storeType')->name('store');
            Route::put('{type}', 'updateType')->whereUlid('type')->name('update');
        });
        Route::get('projects/{project}/settings', 'project')->whereUlid('project')->name('settings');
        Route::put('projects/{project}/settings', 'saveProject')->whereUlid('project')->name('settings.save');
    });
    Route::controller(FieldController::class)->middleware('permission:work.custom_fields.manage')->prefix('fields')->name('fields.')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::put('{field}', 'update')->whereUlid('field')->name('update');
    });
    Route::controller(BoardController::class)->group(function () {
        Route::prefix('projects/{project}')->whereUlid('project')->group(function () {
            Route::get('board', 'board')->name('board');
            Route::put('board', 'save')->name('board.save');
            Route::put('board/view', 'shareView')->name('board.view');
            Route::get('backlog', 'backlog')->name('backlog');
            Route::get('reports', 'reports')->name('reports');
            Route::post('sprints', 'storeSprint')->name('sprints.store');
        });
        Route::prefix('sprints/{sprint}')->whereUlid('sprint')->name('sprints.')->group(function () {
            Route::put('/', 'updateSprint')->name('update');
            Route::delete('/', 'destroySprint')->name('destroy');
            Route::post('start', 'startSprint')->name('start');
            Route::post('close', 'closeSprint')->name('close');
        });
    });
    Route::controller(SearchController::class)->middleware('permission:work.view,anywhere')->group(function () {
        Route::get('words', 'words')->middleware(KeepFlash::class)->name('words');
        Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
        Route::post('bulk', 'bulk')->middleware('throttle:30,1')->name('bulk');
        Route::post('filters', 'store')->name('filters.store');
        Route::put('filters/{filter}', 'update')->whereUlid('filter')->name('filters.update');
        Route::delete('filters/{filter}', 'destroy')->whereUlid('filter')->name('filters.destroy');
        Route::put('filters/{filter}/tile', 'tile')->whereUlid('filter')->name('filters.tile');
    });
    Route::controller(IssueController::class)->group(function () {
        Route::get('/', 'index')->middleware('throttle:work-query')->name('index');
        Route::get('projects/{project}/options', 'options')->whereUlid('project')->name('options');
        Route::get('projects/{project}/deleted', 'deleted')->whereUlid('project')->name('deleted');
        Route::post('projects/{project}', 'store')->whereUlid('project')->name('store');
        Route::prefix('{issue}')->whereUlid(['issue', 'comment', 'link', 'file', 'time', 'check', 'event'])->group(function () {
            Route::get('/', 'show')->name('show');
            Route::patch('/', 'update')->name('update');
            Route::delete('/', 'destroy')->name('destroy');
            Route::post('restore', 'restore')->name('restore');
            Route::post('move', 'move')->name('move');
            Route::post('approval', 'ask')->middleware('throttle:30,1')->name('approval');
            Route::post('rank', 'rank')->name('rank');
            Route::post('drop', 'drop')->name('drop');
            Route::put('watch', 'watch')->name('watch');
            Route::post('comments', 'comment')->middleware('throttle:60,1')->name('comments.store');
            Route::put('comments/{comment}', 'editComment')->name('comments.update');
            Route::delete('comments/{comment}', 'removeComment')->name('comments.destroy');
            Route::delete('history/{event}', 'emptyEvent')->name('history.destroy');
            Route::post('checks', 'addCheck')->middleware('throttle:60,1')->name('checks.store');
            Route::patch('checks/{check}', 'updateCheck')->name('checks.update');
            Route::delete('checks/{check}', 'removeCheck')->name('checks.destroy');
            Route::post('links', 'link')->name('links.store');
            Route::delete('links/{link}', 'unlink')->name('links.destroy');
            Route::post('files', 'attach')->middleware('throttle:60,1')->name('files.store');
            Route::get('files/{file}', 'file')->name('files.show');
            Route::post('time', 'book')->middleware('throttle:60,1')->name('time.store');
            Route::post('timer', 'startTimer')->middleware('throttle:60,1')->name('timer.start');
            Route::post('timer/stop', 'stopTimer')->name('timer.stop');
            Route::delete('time/{time}', 'removeTime')->name('time.destroy');
            Route::delete('files/{file}', 'detach')->name('files.destroy');
        });
    });
});

Route::prefix('api/v1/tasks')->name('api.v1.work.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:work'])
    ->controller(WorkApiController::class)
    ->group(function () {
        Route::middleware('scope:work:read')->group(function () {
            Route::middleware('permission:work.view,anywhere')->group(function () {
                Route::get('/', 'index')->middleware('throttle:work-query')->name('index');
                Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
                Route::get('filters', 'filters')->name('filters.index');
            });
            Route::get('types', 'types')->middleware('permission:work.issue_types.manage')->name('types.index');
            Route::get('fields', 'fields')->middleware('permission:work.custom_fields.manage')->name('fields.index');
            Route::prefix('projects/{project}')->whereUlid('project')->group(function () {
                Route::get('options', 'options')->name('options');
                Route::get('deleted', 'deleted')->name('deleted');
                Route::get('board', 'board')->name('board');
                Route::get('backlog', 'backlog')->name('backlog');
                Route::get('reports', 'reports')->name('reports');
                Route::get('settings', 'settings')->name('settings');
            });
            Route::get('{issue}', 'show')->whereUlid('issue')->name('show');
            Route::get('{issue}/files/{file}', 'file')->whereUlid(['issue', 'file'])->name('files.show');
        });
        Route::middleware('scope:work:write')->group(function () {
            Route::middleware('permission:work.view,anywhere')->group(function () {
                Route::post('bulk', 'bulk')->middleware('throttle:30,1')->name('bulk');
                Route::post('filters', 'storeFilter')->name('filters.store');
                Route::put('filters/{filter}', 'updateFilter')->whereUlid('filter')->name('filters.update');
                Route::delete('filters/{filter}', 'destroyFilter')->whereUlid('filter')->name('filters.destroy');
            });
            Route::post('types', 'storeType')->middleware('permission:work.issue_types.manage')->name('types.store');
            Route::post('fields', 'storeField')->middleware('permission:work.custom_fields.manage')->name('fields.store');
            Route::put('fields/{field}', 'updateField')->whereUlid('field')->middleware('permission:work.custom_fields.manage')->name('fields.update');
            Route::put('types/{type}', 'updateType')->whereUlid('type')->middleware('permission:work.issue_types.manage')->name('types.update');
            Route::prefix('projects/{project}')->whereUlid('project')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::put('board', 'saveBoard')->name('board.save');
                Route::put('board/view', 'shareBoardView')->name('board.view');
                Route::put('settings', 'saveSettings')->name('settings.save');
                Route::post('sprints', 'storeSprint')->name('sprints.store');
            });
            Route::prefix('sprints/{sprint}')->whereUlid('sprint')->name('sprints.')->group(function () {
                Route::put('/', 'updateSprint')->name('update');
                Route::delete('/', 'destroySprint')->name('destroy');
                Route::post('start', 'startSprint')->name('start');
                Route::post('close', 'closeSprint')->name('close');
            });
            Route::prefix('{issue}')->whereUlid(['issue', 'comment', 'link', 'file', 'time', 'check', 'event'])->group(function () {
                Route::patch('/', 'update')->name('update');
                Route::delete('/', 'destroy')->name('destroy');
                Route::post('restore', 'restore')->name('restore');
                Route::post('move', 'move')->name('move');
                Route::post('approval', 'ask')->middleware('throttle:30,1')->name('approval');
                Route::post('rank', 'rank')->name('rank');
                Route::post('drop', 'drop')->name('drop');
                Route::put('watch', 'watch')->name('watch');
                Route::post('comments', 'comment')->name('comments.store');
                Route::put('comments/{comment}', 'editComment')->name('comments.update');
                Route::delete('comments/{comment}', 'removeComment')->name('comments.destroy');
                Route::delete('history/{event}', 'emptyEvent')->name('history.destroy');
                Route::post('checks', 'addCheck')->name('checks.store');
                Route::patch('checks/{check}', 'updateCheck')->name('checks.update');
                Route::delete('checks/{check}', 'removeCheck')->name('checks.destroy');
                Route::post('links', 'link')->name('links.store');
                Route::delete('links/{link}', 'unlink')->name('links.destroy');
                Route::post('files', 'attach')->name('files.store');
                Route::post('time', 'book')->name('time.store');
                Route::post('timer', 'startTimer')->middleware('scope:timesheets:write')->name('timer.start');
                Route::post('timer/stop', 'stopTimer')->middleware('scope:timesheets:write')->name('timer.stop');
                Route::delete('time/{time}', 'removeTime')->name('time.destroy');
                Route::delete('files/{file}', 'detach')->name('files.destroy');
            });
        });
    });

<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\ServiceDesk\Http\ConfirmController;
use Modules\ServiceDesk\Http\DeskApiController;
use Modules\ServiceDesk\Http\DeskController;
use Modules\ServiceDesk\Http\LeadStaffToDesk;
use Modules\ServiceDesk\Http\PortalAccessApiController;
use Modules\ServiceDesk\Http\PortalAccessController;
use Modules\ServiceDesk\Http\PortalController;
use Modules\ServiceDesk\Http\QuestionController;
use Modules\ServiceDesk\Http\RatingController;
use Modules\ServiceDesk\Http\RatingReportApiController;
use Modules\ServiceDesk\Http\RatingReportController;
use Modules\ServiceDesk\Http\SettingsApiController;
use Modules\ServiceDesk\Http\SettingsController;
use Modules\ServiceDesk\Http\StartController;
use Modules\ServiceDesk\Http\StopController;
use Modules\ServiceDesk\Http\TargetReportApiController;
use Modules\ServiceDesk\Http\TargetReportController;
use Modules\ServiceDesk\Http\TargetsApiController;
use Modules\ServiceDesk\Http\TargetsController;

// Requests for staff. Which of them somebody sees is asked with each: by the project of its task.
Route::middleware(['web', 'auth', 'verified', 'module:servicedesk'])->prefix('service-desk')->name('service_desk.')->group(function () {
    Route::controller(DeskController::class)->middleware('permission:servicedesk.view_queues')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
        Route::prefix('queues')->name('queues.')->middleware('permission:servicedesk.portal.manage')->group(function () {
            Route::post('/', 'storeQueue')->name('store');
            Route::put('{queue}', 'updateQueue')->whereUlid('queue')->name('update');
            Route::delete('{queue}', 'destroyQueue')->whereUlid('queue')->name('destroy');
        });
        Route::middleware('permission:servicedesk.agent')->group(function () {
            Route::get('requests/new', 'create')->name('create');
            Route::post('requests', 'store')->middleware('throttle:60,1')->name('store');
            Route::post('handovers', 'settle')->name('handovers.settle');
        });
        Route::prefix('requests/{item}')->whereUlid('item')->group(function () {
            Route::get('/', 'show')->name('show');
            Route::put('contact', 'contact')->middleware('permission:servicedesk.agent')->name('contact');
            Route::post('messages', 'reply')->middleware(['permission:servicedesk.reply_public', 'throttle:60,1'])->name('reply');
            // A page waits for it while the person goes on; nothing of the request changes.
            Route::post('draft', 'draft')->middleware(['permission:servicedesk.reply_public', 'throttle:20,1', KeepFlash::class])->name('draft');
            Route::prefix('sort')->name('sort.')->middleware('permission:servicedesk.agent')->group(function () {
                Route::post('/', 'sort')->middleware('throttle:20,1')->name('ask');
                Route::put('/', 'decideSort')->name('decide');
                Route::delete('/', 'dismissSort')->name('dismiss');
                Route::post('undo', 'undoSort')->name('undo');
            });
            Route::post('place', 'place')->middleware('permission:servicedesk.agent')->name('place');
            Route::post('take', 'take')->middleware('permission:servicedesk.agent')->name('take');
            Route::post('time', 'time')->middleware(['permission:timesheets.book', 'throttle:60,1'])->name('time');
            Route::get('files/{file}', 'file')->whereUlid('file')->name('files.show');
            Route::post('files/{file}/task', 'attach')->whereUlid('file')->middleware('throttle:60,1')->name('files.attach');
        });
    });

    // The first day (S-1988).
    Route::controller(StartController::class)->prefix('start')->name('start.')->middleware('permission:servicedesk.portal.manage')->group(function () {
        Route::put('steps/{step}', 'skip')->name('skip');
        Route::post('sample', 'add')->middleware('throttle:10,1')->name('sample.add');
        Route::delete('sample', 'remove')->middleware('throttle:10,1')->name('sample.remove');
    });

    Route::controller(SettingsController::class)->prefix('settings')->name('settings.')->group(function () {
        Route::get('/', 'edit')->middleware('permission:servicedesk.portal.manage')->name('edit');
        Route::put('/', 'update')->middleware('permission:servicedesk.portal.manage')->name('update');
        Route::put('statuses', 'statuses')->middleware('permission:servicedesk.portal.manage')->name('statuses');
        Route::get('kinds', 'types')->middleware('permission:servicedesk.request_types.manage')->name('types.index');
        Route::post('kinds', 'storeType')->middleware('permission:servicedesk.request_types.manage')->name('types.store');
        Route::put('kinds/{type}', 'updateType')->whereUlid('type')->middleware('permission:servicedesk.request_types.manage')->name('types.update');
    });

    Route::controller(TargetsController::class)->prefix('settings')->name('settings.')->middleware('permission:servicedesk.sla.manage')->group(function () {
        Route::prefix('hours')->name('hours.')->group(function () {
            Route::post('/', 'storeHours')->name('store');
            Route::put('{service}', 'updateHours')->whereUlid('service')->name('update');
            Route::delete('{service}', 'destroyHours')->whereUlid('service')->name('destroy');
        });
        Route::prefix('targets')->name('targets.')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::put('{set}', 'update')->whereUlid('set')->name('update');
            Route::delete('{set}', 'destroy')->whereUlid('set')->name('destroy');
        });
    });

    Route::controller(TargetReportController::class)->prefix('reports/targets')->name('reports.targets.')->middleware('permission:servicedesk.reports.view')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
    });
    Route::controller(RatingReportController::class)->prefix('reports/satisfaction')->name('reports.satisfaction.')->middleware('permission:servicedesk.reports.view')->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
    });

    // On the page of a customer: its contacts in the portal, and where its requests go.
    Route::controller(PortalAccessController::class)->prefix('customers/{company}')->whereUlid('company')->name('customers.')->middleware('permission:crm.view')->group(function () {
        Route::put('place', 'place')->middleware('permission:servicedesk.agent')->name('place');
        Route::middleware('permission:servicedesk.portal.invite')->group(function () {
            Route::post('contacts/{contact}', 'invite')->whereUlid('contact')->middleware('throttle:30,1')->name('invite');
        });
    });
});

// What takes something back works without a license too (S-1998); what gives more asks for the license itself.
Route::middleware(['web', 'auth', 'verified', 'module:servicedesk,ending'])->prefix('service-desk')->name('service_desk.')->whereUlid(['item', 'message', 'company', 'account'])->group(function () {
    Route::delete('requests/{item}/messages/{message}', [DeskController::class, 'removeText'])->middleware(['permission:servicedesk.view_queues', 'permission:servicedesk.portal.manage'])->name('messages.remove');
    Route::controller(PortalAccessController::class)->prefix('customers/{company}/accounts/{account}')->name('customers.')->middleware(['permission:crm.view', 'permission:servicedesk.portal.invite'])->group(function () {
        Route::patch('/', 'change')->name('change');
        Route::delete('/', 'close')->name('close');
    });
});

// The portal of customers (S-1970). Staff who open it are led to the service desk.
Route::middleware(['web', 'auth', 'module:servicedesk', LeadStaffToDesk::class, 'access:portal'])->prefix('portal')->name('portal.')->group(function () {
    Route::controller(PortalController::class)->group(function () {
        Route::get('/', 'index')->name('home');
        Route::get('new', 'create')->name('requests.create');
        Route::post('requests', 'store')->middleware('throttle:30,1')->name('requests.store');
        Route::prefix('requests/{number}')->where(['number' => '[1-9]\d{0,8}'])->name('requests.')->group(function () {
            Route::get('/', 'show')->name('show');
            Route::post('messages', 'answer')->middleware('throttle:30,1')->name('answer');
            Route::post('solved', 'solved')->middleware('throttle:30,1')->name('solved');
            Route::post('again', 'again')->middleware('throttle:30,1')->name('again');
            Route::post('rating', [RatingController::class, 'rate'])->middleware('throttle:30,1')->name('rate');
            Route::get('files/{file}', 'file')->whereUlid('file')->name('file');
            Route::get('files/{file}/download', 'download')->whereUlid('file')->name('download');
        });
        Route::get('help', 'help')->name('help');
        Route::get('settings', 'settings')->name('settings.edit');
        Route::put('settings', 'saveSettings')->name('settings.update');
        Route::post('second-step/later', 'declineSecondStep')->name('second_step.decline');
    });
    Route::post('questions/{question}', [QuestionController::class, 'store'])->whereUlid('question')->middleware('throttle:30,1')->name('questions.store');
    Route::controller(ConfirmController::class)->prefix('confirm/{account}')->whereUlid('account')->name('confirm.')->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'store')->name('store');
    });
});

// How satisfied somebody is, by the link of a mail (S-1906). Opening the page rates nothing.
Route::middleware(['web', 'module:servicedesk', 'access:public', 'throttle:60,1'])->prefix('service-desk/ratings/{rating}/{key}')->whereUlid('rating')->where(['key' => '[a-f0-9]{40}'])->name('service_desk.rating.')->controller(RatingController::class)->group(function () {
    Route::get('/', 'show')->name('show');
    Route::post('/', 'store')->name('store');
});

// "Do not ask me again" takes something back.
Route::post('service-desk/ratings/{rating}/{key}/stop', [RatingController::class, 'stop'])->middleware(['web', 'module:servicedesk,ending', 'access:public', 'throttle:60,1'])->whereUlid('rating')->where(['key' => '[a-f0-9]{40}'])->name('service_desk.rating.stop');

// Stops mails about requests without signing in (S-1974). Opening the page stops nothing.
Route::middleware(['web', 'module:servicedesk,ending', 'access:public', 'throttle:60,1'])->prefix('service-desk/mails/{mail}/{key}')->whereUlid('mail')->where(['key' => '[a-f0-9]{40}'])->name('service_desk.stop.')->controller(StopController::class)->group(function () {
    Route::get('/', 'show')->name('show');
    Route::post('/', 'store')->name('store');
});

Route::prefix('api/v1/service-desk')->name('api.v1.service_desk.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:servicedesk'])
    ->group(function () {
        Route::controller(DeskApiController::class)->middleware('permission:servicedesk.view_queues')->group(function () {
            Route::get('requests', 'index')->middleware('scope:servicedesk:read')->name('index');
            Route::get('requests/export', 'export')->middleware(['scope:servicedesk:read', 'throttle:20,1'])->name('export');
            Route::get('kinds', 'kinds')->middleware('scope:servicedesk:read')->name('kinds');
            Route::post('requests', 'store')->middleware(['scope:servicedesk:write', 'permission:servicedesk.agent', 'throttle:60,1'])->name('store');
            Route::get('handovers', 'handovers')->middleware(['scope:servicedesk:read', 'permission:servicedesk.agent'])->name('handovers.index');
            Route::post('handovers', 'settle')->middleware(['scope:servicedesk:write', 'permission:servicedesk.agent'])->name('handovers.settle');
            Route::prefix('queues')->name('queues.')->group(function () {
                Route::get('/', 'queues')->middleware('scope:servicedesk:read')->name('index');
                Route::middleware(['scope:servicedesk:write', 'permission:servicedesk.portal.manage'])->group(function () {
                    Route::post('/', 'storeQueue')->name('store');
                    Route::put('{queue}', 'updateQueue')->whereUlid('queue')->name('update');
                    Route::delete('{queue}', 'destroyQueue')->whereUlid('queue')->name('destroy');
                });
            });
            Route::prefix('requests/{item}')->whereUlid('item')->group(function () {
                Route::get('/', 'show')->middleware('scope:servicedesk:read')->name('show');
                Route::post('messages', 'reply')->middleware(['scope:servicedesk:write', 'permission:servicedesk.reply_public', 'throttle:60,1'])->name('reply');
                Route::post('draft', 'draft')->middleware(['scope:ai:write', 'scope:servicedesk:read', 'permission:servicedesk.reply_public', 'throttle:20,1'])->name('draft');
                Route::prefix('sort')->name('sort.')->middleware(['scope:servicedesk:write', 'permission:servicedesk.agent'])->group(function () {
                    Route::post('/', 'sort')->middleware(['scope:ai:write', 'throttle:20,1'])->name('ask');
                    Route::put('/', 'decideSort')->name('decide');
                    Route::delete('/', 'dismissSort')->name('dismiss');
                    Route::post('undo', 'undoSort')->name('undo');
                });
                Route::post('place', 'place')->middleware(['scope:servicedesk:write', 'permission:servicedesk.agent'])->name('place');
                Route::put('contact', 'contact')->middleware(['scope:servicedesk:write', 'permission:servicedesk.agent'])->name('contact');
                Route::post('take', 'take')->middleware(['scope:servicedesk:write', 'permission:servicedesk.agent'])->name('take');
                Route::post('time', 'time')->middleware(['scope:timesheets:write', 'permission:timesheets.book', 'throttle:60,1'])->name('time');
                Route::get('files/{file}', 'file')->whereUlid('file')->middleware('scope:servicedesk:read')->name('files.show');
                Route::post('files/{file}/task', 'attach')->whereUlid('file')->middleware(['scope:servicedesk:write', 'throttle:60,1'])->name('files.attach');
            });
        });
        Route::controller(TargetReportApiController::class)->prefix('reports/targets')->name('reports.targets.')->middleware(['scope:servicedesk:read', 'permission:servicedesk.reports.view'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
        });
        Route::controller(StartController::class)->prefix('start')->name('start.')->middleware('permission:servicedesk.portal.manage')->group(function () {
            Route::get('/', 'apiShow')->middleware('scope:servicedesk:read')->name('show');
            Route::put('steps/{step}', 'apiSkip')->middleware('scope:servicedesk:write')->name('skip');
            Route::post('sample', 'apiAdd')->middleware(['scope:servicedesk:write', 'scope:crm:write', 'throttle:10,1'])->name('sample.add');
            Route::delete('sample', 'apiRemove')->middleware(['scope:servicedesk:write', 'scope:crm:write', 'throttle:10,1'])->name('sample.remove');
        });
        Route::controller(RatingReportApiController::class)->prefix('reports/satisfaction')->name('reports.satisfaction.')->middleware(['scope:servicedesk:read', 'permission:servicedesk.reports.view'])->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
        });
        Route::controller(SettingsApiController::class)->prefix('settings')->name('settings.')->group(function () {
            Route::get('/', 'edit')->middleware(['scope:servicedesk:read', 'permission:servicedesk.portal.manage'])->name('edit');
            Route::put('/', 'update')->middleware(['scope:servicedesk:write', 'permission:servicedesk.portal.manage'])->name('update');
            Route::put('statuses', 'statuses')->middleware(['scope:servicedesk:write', 'permission:servicedesk.portal.manage'])->name('statuses');
            Route::get('kinds', 'types')->middleware(['scope:servicedesk:read', 'permission:servicedesk.request_types.manage'])->name('types.index');
            Route::post('kinds', 'storeType')->middleware(['scope:servicedesk:write', 'permission:servicedesk.request_types.manage'])->name('types.store');
            Route::put('kinds/{type}', 'updateType')->whereUlid('type')->middleware(['scope:servicedesk:write', 'permission:servicedesk.request_types.manage'])->name('types.update');
        });
        Route::controller(TargetsApiController::class)->prefix('settings')->name('settings.')->middleware('permission:servicedesk.sla.manage')->group(function () {
            Route::prefix('hours')->name('hours.')->group(function () {
                Route::get('/', 'hours')->middleware('scope:servicedesk:read')->name('index');
                Route::post('/', 'storeHours')->middleware('scope:servicedesk:write')->name('store');
                Route::put('{service}', 'updateHours')->whereUlid('service')->middleware('scope:servicedesk:write')->name('update');
                Route::delete('{service}', 'destroyHours')->whereUlid('service')->middleware('scope:servicedesk:write')->name('destroy');
            });
            Route::prefix('targets')->name('targets.')->group(function () {
                Route::get('/', 'index')->middleware('scope:servicedesk:read')->name('index');
                Route::post('/', 'store')->middleware('scope:servicedesk:write')->name('store');
                Route::put('{set}', 'update')->whereUlid('set')->middleware('scope:servicedesk:write')->name('update');
                Route::delete('{set}', 'destroy')->whereUlid('set')->middleware('scope:servicedesk:write')->name('destroy');
            });
        });
        Route::controller(PortalAccessApiController::class)->prefix('customers/{company}')->whereUlid('company')->name('customers.')->middleware('permission:crm.view')->group(function () {
            Route::get('/', 'show')->middleware('scope:servicedesk:read')->name('show');
            Route::put('place', 'place')->middleware(['scope:servicedesk:write', 'permission:servicedesk.agent'])->name('place');
            Route::middleware(['scope:servicedesk:write', 'permission:servicedesk.portal.invite'])->group(function () {
                Route::post('contacts/{contact}', 'invite')->whereUlid('contact')->middleware('throttle:30,1')->name('invite');
            });
        });
    });
Route::prefix('api/v1/service-desk')->name('api.v1.service_desk.')->whereUlid(['item', 'message', 'company', 'account'])
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:servicedesk,ending', 'scope:servicedesk:write'])
    ->group(function () {
        Route::delete('requests/{item}/messages/{message}', [DeskApiController::class, 'removeText'])->middleware(['permission:servicedesk.view_queues', 'permission:servicedesk.portal.manage'])->name('messages.remove');
        Route::controller(PortalAccessApiController::class)->prefix('customers/{company}/accounts/{account}')->name('customers.')->middleware(['permission:crm.view', 'permission:servicedesk.portal.invite'])->group(function () {
            Route::patch('/', 'change')->name('change');
            Route::delete('/', 'close')->name('close');
        });
    });

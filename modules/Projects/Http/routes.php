<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;
use Modules\Projects\Http\CategoryController;
use Modules\Projects\Http\ContractController;
use Modules\Projects\Http\HealthRuleController;
use Modules\Projects\Http\HistoryApiController;
use Modules\Projects\Http\HistoryController;
use Modules\Projects\Http\KickoffController;
use Modules\Projects\Http\MemberController;
use Modules\Projects\Http\PlanApiController;
use Modules\Projects\Http\PlanController;
use Modules\Projects\Http\PortfolioController;
use Modules\Projects\Http\ProjectApiController;
use Modules\Projects\Http\ProjectController;
use Modules\Projects\Http\ProjectFieldController;
use Modules\Projects\Http\RoleQuotaController;
use Modules\Projects\Http\RoundingController;
use Modules\Projects\Http\StatusReportApiController;
use Modules\Projects\Http\StatusReportController;
use Modules\Projects\Http\TemplateApiController;
use Modules\Projects\Http\TemplateController;
use Modules\Projects\Http\WorkPackageController;
use Modules\Projects\Http\WorkPackagePasteController;

// Projects (S-0940 to S-0942). The list holds only projects the user may open.
Route::middleware(['web', 'auth', 'verified', 'module:projects'])->prefix('projects')->name('projects.')->group(function () {
    Route::get('/', [ProjectController::class, 'index'])->middleware('access:self')->name('index');
    // The portfolio table (BL-053): the same projects as the list, one table with figures, grouped.
    Route::get('portfolio', [PortfolioController::class, 'index'])->middleware('access:self')->name('portfolio');
    Route::post('/', [ProjectController::class, 'store'])->middleware(['permission:projects.create', 'throttle:60,1'])->name('store');

    // Templates (PRD-TPL-01): a shipped one has a name, one of the company an id.
    Route::controller(TemplateController::class)->middleware('permission:projects.create')->prefix('templates')->name('templates.')->where(['template' => '[a-z_]{1,40}|[0-9a-zA-Z]{26}'])->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'import')->middleware('throttle:30,1')->name('import');
        Route::get('{template}', 'export')->name('export');
        Route::post('{template}/projects', 'start')->middleware('throttle:60,1')->name('start');
        Route::delete('{template}', 'destroy')->name('destroy');
    });

    // The own fields on projects (BL-052): the rights of the settings.
    Route::controller(ProjectFieldController::class)->middleware('permission:core.settings.manage')->prefix('fields')->name('fields.')->group(function () {
        Route::get('/', 'edit')->name('edit');
        Route::put('/', 'update')->middleware('throttle:30,1')->name('update');
    });

    // The service categories and their tax class (S-1829).
    Route::controller(CategoryController::class)->middleware('permission:core.settings.manage')->prefix('categories')->name('categories.')->group(function () {
        Route::get('/', 'edit')->name('edit');
        Route::put('/', 'update')->middleware('throttle:30,1')->name('update');
    });

    // When a project is amber or red (S-1921).
    Route::controller(HealthRuleController::class)->name('health_rules.')->group(function () {
        Route::middleware('permission:core.settings.manage')->group(function () {
            Route::get('health-rules', 'edit')->name('edit');
            Route::put('health-rules', 'update')->middleware('throttle:30,1')->name('update');
        });
        Route::middleware('permission:projects.manage,project')->whereUlid('project')->name('project.')->group(function () {
            Route::get('{project}/health-rules', 'editProject')->name('edit');
            Route::put('{project}/health-rules', 'updateProject')->middleware('throttle:30,1')->name('update');
        });
    });

    // Rounding of the time of a client (S-1836).
    Route::put('rounding/{company}', [RoundingController::class, 'client'])->whereUlid('company')->middleware(['permission:projects.contracts.manage', 'throttle:60,1'])->name('rounding.client');

    Route::prefix('{project}')->whereUlid('project')->group(function () {
        Route::post('template', [TemplateController::class, 'keep'])->middleware(['permission:projects.manage,project', 'throttle:30,1'])->name('template');
        Route::post('copy', [TemplateController::class, 'copy'])->middleware(['permission:projects.create', 'permission:projects.manage,project', 'throttle:30,1'])->name('copy');
        // What must be settled at the start (S-1805); members see it on the page of the project.
        Route::controller(KickoffController::class)->middleware(['permission:projects.manage,project', 'throttle:120,1'])->prefix('kickoff')->name('kickoff.')->group(function () {
            Route::post('/', 'begin')->name('begin');
            Route::put('/', 'update')->name('update');
            Route::put('closed', 'close')->name('close');
            Route::put('points/{point}', 'tick')->whereUlid('point')->name('tick');
        });
        Route::get('/', [ProjectController::class, 'show'])->middleware('permission:projects.view,project')->name('show');
        Route::get('history', [HistoryController::class, 'show'])->middleware('permission:projects.view,project')->name('history');
        Route::put('/', [ProjectController::class, 'update'])->middleware('permission:projects.manage,project')->name('update');
        // The status reports (BL-060): a sealed report is refused with 422 in the domain.
        Route::controller(StatusReportController::class)->prefix('status-reports')->name('reports.')->whereUlid('report')->group(function () {
            Route::get('/', 'index')->middleware('permission:projects.view,project')->name('index');
            // Whoever writes or approves must also be allowed to read the project.
            Route::middleware(['permission:projects.view,project', 'permission:projects.reports.manage,project', 'throttle:30,1'])->group(function () {
                Route::post('/', 'store')->name('store');
                Route::put('{report}', 'update')->name('update');
                Route::delete('{report}', 'destroy')->name('destroy');
                Route::post('{report}/versions', 'newVersion')->name('version');
                // A suggestion of text by AI, when the company allows it; the report is not changed.
                Route::post('{report}/suggest', 'suggest')->middleware(KeepFlash::class)->name('suggest');
            });
            Route::post('{report}/approve', 'approve')->middleware(['permission:projects.view,project', 'permission:projects.reports.approve,project', 'throttle:30,1'])->name('approve');
            // Only an approved report has a PDF.
            Route::get('{report}/pdf', 'pdf')->middleware(['permission:projects.view,project', 'throttle:60,1'])->name('pdf');
            // Only an approved report is mailed, to contacts of the customer.
            Route::post('{report}/send', 'send')->middleware(['permission:projects.view,project', 'permission:projects.reports.send,project', 'throttle:20,1'])->name('send');
        });
        Route::post('members', [MemberController::class, 'store'])->middleware('permission:projects.members.manage,project')->name('members.store');
        Route::delete('members/{member}', [MemberController::class, 'destroy'])->whereUlid('member')->middleware('permission:projects.members.manage,project')->name('members.destroy');
        Route::post('contracts', [ContractController::class, 'store'])->middleware('permission:projects.contracts.manage,project')->name('contracts.store');
        Route::put('contracts/{contract}', [ContractController::class, 'update'])->whereUlid('contract')->middleware('permission:projects.contracts.manage,project')->name('contracts.update');
        Route::put('contracts/{contract}/quotas', [RoleQuotaController::class, 'update'])->whereUlid('contract')->middleware(['permission:projects.contracts.manage,project', 'permission:projects.budget.view,project'])->name('contracts.quotas');
        Route::post('work-packages', [WorkPackageController::class, 'store'])->middleware('permission:projects.wbs.manage,project')->name('wbs.store');
        Route::put('work-packages/{package}', [WorkPackageController::class, 'update'])->whereUlid('package')->middleware('permission:projects.wbs.manage,project')->name('wbs.update');
        Route::post('work-packages/{package}/move', [WorkPackageController::class, 'move'])->whereUlid('package')->middleware('permission:projects.wbs.manage,project')->name('wbs.move');
        Route::post('work-packages/paste', [WorkPackagePasteController::class, 'store'])->middleware(['permission:projects.wbs.manage,project', 'throttle:30,1'])->name('wbs.paste');
        Route::post('work-packages/paste/undo', [WorkPackagePasteController::class, 'undo'])->middleware(['permission:projects.wbs.manage,project', 'throttle:30,1'])->name('wbs.paste_undo');

        // The plan over time (PRD-GANTT-01). Who may move an item is decided per item.
        Route::controller(PlanController::class)->prefix('plan')->name('plan.')->whereUlid(['item', 'milestone', 'link'])->whereAlpha('type')->group(function () {
            Route::middleware('permission:projects.view,project')->group(function () {
                Route::get('/', 'show')->name('show');
                Route::get('export', 'export')->middleware('throttle:20,1')->name('export');
                Route::put('items/{type}/{item}', 'plan')->name('items.update');
            });
            Route::middleware('permission:projects.wbs.manage,project')->group(function () {
                Route::post('milestones', 'storeMilestone')->name('milestones.store');
                Route::put('milestones/{milestone}', 'updateMilestone')->name('milestones.update');
                Route::delete('milestones/{milestone}', 'destroyMilestone')->name('milestones.destroy');
                Route::post('links', 'link')->name('links.store');
                Route::delete('links/{link}', 'unlink')->name('links.destroy');
            });
        });
    });
});

// The own fields on projects (BL-052): the rights of the settings; changing them needs the scope of the settings.
Route::prefix('api/v1/projects/fields')->name('api.v1.projects.fields.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects', 'permission:core.settings.manage'])
    ->controller(ProjectFieldController::class)
    ->group(function () {
        Route::get('/', 'apiShow')->middleware('scope:projects:read')->name('show');
        Route::put('/', 'apiUpdate')->middleware(['scope:core:admin', 'throttle:30,1'])->name('update');
    });

Route::prefix('api/v1/projects/rounding')->name('api.v1.projects.rounding.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects'])
    ->controller(RoundingController::class)->whereUlid('company')
    ->group(function () {
        Route::get('/', 'apiShow')->middleware(['permission:projects.contracts.manage', 'scope:projects:read'])->name('show');
        Route::put('/', 'apiUpdate')->middleware(['permission:core.settings.manage', 'scope:core:admin', 'throttle:30,1'])->name('update');
        Route::get('{company}', 'apiClient')->middleware(['permission:projects.contracts.manage', 'scope:projects:read'])->name('client');
        Route::put('{company}', 'apiSetClient')->middleware(['permission:projects.contracts.manage', 'scope:projects:write', 'throttle:60,1'])->name('client.update');
    });

Route::prefix('api/v1/projects')->name('api.v1.projects.health_rules.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects'])
    ->controller(HealthRuleController::class)->whereUlid('project')
    ->group(function () {
        Route::get('health-rules', 'apiShow')->middleware(['permission:core.settings.manage', 'scope:projects:read'])->name('show');
        Route::put('health-rules', 'apiUpdate')->middleware(['permission:core.settings.manage', 'scope:core:admin', 'throttle:30,1'])->name('update');
        Route::get('{project}/health-rules', 'apiShowProject')->middleware(['permission:projects.manage,project', 'scope:projects:read'])->name('project.show');
        Route::put('{project}/health-rules', 'apiUpdateProject')->middleware(['permission:projects.manage,project', 'scope:projects:write', 'throttle:60,1'])->name('project.update');
    });

Route::prefix('api/v1/projects/categories')->name('api.v1.projects.categories.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects'])
    ->controller(CategoryController::class)
    ->group(function () {
        Route::get('/', 'apiShow')->middleware(['permission:projects.view,anywhere', 'scope:projects:read'])->name('show');
        Route::put('/', 'apiUpdate')->middleware(['permission:core.settings.manage', 'scope:core:admin', 'throttle:30,1'])->name('update');
    });

Route::prefix('api/v1/projects')->name('api.v1.projects.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects', 'scope:projects:read'])
    ->controller(ProjectApiController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::get('portfolio', [PortfolioController::class, 'api'])->name('portfolio');
        Route::get('latest-changes', [HistoryApiController::class, 'latest'])->name('latest_changes');
        Route::get('{project}', 'show')->whereUlid('project')->name('show');
        // S-1867: as on the pages.
        Route::post('/', 'store')->middleware(['scope:projects:write', 'permission:projects.create', 'throttle:60,1'])->name('store');
        Route::put('{project}', 'update')->whereUlid('project')->middleware(['scope:projects:write', 'permission:projects.manage,project'])->name('update');
        Route::controller(MemberController::class)->prefix('{project}/members')->whereUlid(['project', 'member'])->middleware(['scope:projects:write', 'permission:projects.members.manage,project'])->name('members.')->group(function () {
            Route::post('/', 'apiStore')->name('store');
            Route::delete('{member}', 'apiDestroy')->name('destroy');
        });
        Route::controller(WorkPackageController::class)->prefix('{project}/work-packages')->whereUlid(['project', 'package'])->middleware(['scope:projects:write', 'permission:projects.wbs.manage,project'])->name('wbs.')->group(function () {
            Route::post('/', 'apiStore')->name('store');
            Route::put('{package}', 'apiUpdate')->name('update');
        });
        Route::get('{project}/figures', 'figures')->whereUlid('project')->middleware('permission:projects.view,project')->name('figures');
        Route::get('{project}/figures/explained', 'explained')->whereUlid('project')->middleware('permission:projects.view,project')->name('figures.explained');
        Route::put('{project}/work-packages/{package}/fields', [ProjectFieldController::class, 'apiPackage'])->whereUlid(['project', 'package'])->middleware(['scope:projects:write', 'permission:projects.wbs.manage,project'])->name('work_packages.fields');
        Route::post('{project}/contracts', [ContractController::class, 'apiStore'])->whereUlid('project')->middleware(['scope:projects:write', 'permission:projects.contracts.manage,project'])->name('contracts.store');
        Route::put('{project}/contracts/{contract}', [ContractController::class, 'apiUpdate'])->whereUlid(['project', 'contract'])->middleware(['scope:projects:write', 'permission:projects.contracts.manage,project'])->name('contracts.update');
        // Hours of job roles (S-1841): for who may see the budget.
        Route::get('{project}/contracts/{contract}/quotas', [RoleQuotaController::class, 'apiShow'])->whereUlid(['project', 'contract'])->middleware('permission:projects.budget.view,project')->name('contracts.quotas.show');
        Route::put('{project}/contracts/{contract}/quotas', [RoleQuotaController::class, 'apiUpdate'])->whereUlid(['project', 'contract'])->middleware(['scope:projects:write', 'permission:projects.contracts.manage,project', 'permission:projects.budget.view,project'])->name('contracts.quotas.update');
        Route::put('{project}/contracts/{contract}/fields', [ProjectFieldController::class, 'apiContract'])->whereUlid(['project', 'contract'])->middleware(['scope:projects:write', 'permission:projects.contracts.manage,project'])->name('contracts.fields');
        Route::get('{project}/history', [HistoryApiController::class, 'show'])->whereUlid('project')->middleware('permission:projects.view,project')->name('history');
        Route::controller(KickoffController::class)->prefix('{project}/kickoff')->whereUlid(['project', 'point'])->name('kickoff.')->group(function () {
            Route::get('/', 'apiShow')->middleware('permission:projects.view,project')->name('show');
            Route::middleware(['scope:projects:write', 'permission:projects.manage,project'])->group(function () {
                Route::post('/', 'apiBegin')->name('begin');
                Route::put('/', 'apiUpdate')->name('update');
                Route::put('closed', 'apiClose')->name('close');
                Route::put('points/{point}', 'apiTick')->name('tick');
            });
        });
    });

// Project templates (PRD-TPL-01).
Route::prefix('api/v1/projects')->name('api.v1.projects.templates.')->where(['template' => '[a-z_]{1,40}|[0-9a-zA-Z]{26}'])->whereUlid('project')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects'])
    ->controller(TemplateApiController::class)
    ->group(function () {
        Route::middleware(['scope:projects:read', 'permission:projects.create'])->group(function () {
            Route::get('templates', 'index')->name('index');
            Route::get('templates/{template}', 'show')->name('show');
        });
        Route::middleware(['scope:projects:write', 'permission:projects.create'])->group(function () {
            Route::post('templates', 'import')->name('import');
            Route::post('templates/{template}/projects', 'start')->name('start');
            Route::delete('templates/{template}', 'destroy')->name('destroy');
        });
        Route::post('{project}/template', 'keep')->middleware(['scope:projects:write', 'permission:projects.manage,project'])->name('keep');
        Route::post('{project}/copy', 'copy')->middleware(['scope:projects:write', 'permission:projects.create', 'permission:projects.manage,project', 'throttle:30,1'])->name('copy');
    });

// The plan over time (PRD-GANTT-01): work packages and milestones; tasks have their own API.
Route::prefix('api/v1/projects/{project}/plan')->name('api.v1.projects.plan.')->whereUlid(['project', 'item', 'milestone', 'link'])->whereIn('type', ['package', 'milestone'])
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects'])
    ->controller(PlanApiController::class)
    ->group(function () {
        Route::get('/', 'show')->middleware(['scope:projects:read', 'permission:projects.view,project'])->name('show');
        Route::get('export', 'export')->middleware(['scope:projects:read', 'permission:projects.view,project', 'throttle:20,1'])->name('export');
        Route::middleware(['scope:projects:write', 'permission:projects.wbs.manage,project'])->group(function () {
            Route::put('items/{type}/{item}', 'plan')->name('items.update');
            Route::post('milestones', 'storeMilestone')->name('milestones.store');
            Route::put('milestones/{milestone}', 'updateMilestone')->name('milestones.update');
            Route::delete('milestones/{milestone}', 'destroyMilestone')->name('milestones.destroy');
            Route::post('links', 'link')->name('links.store');
            Route::delete('links/{link}', 'unlink')->name('links.destroy');
        });
    });

// Owner, assignees and plan of a work package (S-0942).
Route::prefix('api/v1/projects')->name('api.v1.projects.')
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects', 'scope:projects:write'])
    ->controller(ProjectApiController::class)
    ->group(function () {
        Route::put('{project}/work-packages/{package}/people', 'people')->whereUlid(['project', 'package'])->middleware('permission:projects.wbs.manage,project')->name('wbs.people');
        Route::put('{project}/work-packages/{package}/plan', 'plan')->whereUlid(['project', 'package'])->middleware('permission:projects.wbs.manage,project')->name('wbs.plan');
        // It answers the whole order, so a token also needs to read.
        Route::post('{project}/work-packages/{package}/move', 'move')->whereUlid(['project', 'package'])->middleware(['scope:projects:read', 'permission:projects.wbs.manage,project'])->name('wbs.move');
        Route::post('{project}/work-packages/paste', [WorkPackagePasteController::class, 'store'])->whereUlid('project')->middleware(['permission:projects.wbs.manage,project', 'throttle:30,1'])->name('wbs.paste');
        Route::post('{project}/work-packages/paste/undo', [WorkPackagePasteController::class, 'undo'])->whereUlid('project')->middleware(['permission:projects.wbs.manage,project', 'throttle:30,1'])->name('wbs.paste_undo');
    });

// The status reports of a project (BL-060): reading needs projects.view, writing and approving each their own right in the project.
Route::prefix('api/v1/projects/{project}/status-reports')->name('api.v1.projects.status_reports.')->whereUlid(['project', 'report'])
    ->middleware(['api', 'throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api', 'module:projects'])
    ->controller(StatusReportApiController::class)
    ->group(function () {
        Route::get('/', 'index')->middleware(['scope:projects:read', 'permission:projects.view,project'])->name('index');
        Route::get('{report}/pdf', 'pdf')->middleware(['scope:projects:read', 'permission:projects.view,project', 'throttle:60,1'])->name('pdf');
        Route::post('{report}/send', 'send')->middleware(['scope:projects:write', 'permission:projects.view,project', 'permission:projects.reports.send,project', 'throttle:20,1'])->name('send');
        // Whoever writes or approves must also be allowed to read the project.
        Route::middleware(['scope:projects:write', 'throttle:30,1', 'permission:projects.view,project'])->group(function () {
            Route::post('/', 'store')->middleware('permission:projects.reports.manage,project')->name('store');
            Route::put('{report}', 'update')->middleware('permission:projects.reports.manage,project')->name('update');
            Route::delete('{report}', 'destroy')->middleware('permission:projects.reports.manage,project')->name('destroy');
            Route::post('{report}/approve', 'approve')->middleware('permission:projects.reports.approve,project')->name('approve');
            Route::post('{report}/versions', 'newVersion')->middleware('permission:projects.reports.manage,project')->name('version');
            Route::post('{report}/suggest', 'suggest')->middleware(['scope:ai:write', 'permission:projects.reports.manage,project'])->name('suggest');
        });
    });

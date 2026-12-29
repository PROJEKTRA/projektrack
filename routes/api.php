<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Controllers\Admin\IntegrationController;
use App\Http\Controllers\Admin\SignInNetworkController;
use App\Http\Controllers\Api\V1\AddressController;
use App\Http\Controllers\Api\V1\AuditController;
use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CompanyBasicsController;
use App\Http\Controllers\Api\V1\ContactDataController;
use App\Http\Controllers\Api\V1\DepartmentController;
use App\Http\Controllers\Api\V1\ExternalSharingController;
use App\Http\Controllers\Api\V1\FigureController;
use App\Http\Controllers\Api\V1\FileController;
use App\Http\Controllers\Api\V1\GettingStartedController;
use App\Http\Controllers\Api\V1\GlobalSearchController;
use App\Http\Controllers\Api\V1\LanguageController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\ModuleApiController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PersonDataController;
use App\Http\Controllers\Api\V1\RoleController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\SystemController;
use App\Http\Controllers\Api\V1\TourController;
use App\Http\Controllers\Api\V1\UserController;
use App\Http\Controllers\Api\V1\UserLockController;
use App\Http\Controllers\SampleController;
use App\Http\Controllers\SavedViewController;
use App\Http\Middleware\GuardApiRequest;
use App\Http\Middleware\SetLocale;
use Illuminate\Support\Facades\Route;

/*
 * REST API v1 (S-0913). Personal access tokens only; every route needs a
 * token scope ("scope:") and the same permissions as the UI ("permission:"),
 * inside the tenant of the host. Each route is described by #[ApiOperation]
 * and documented in docs/api/openapi.json (php artisan projektrack:api:openapi).
 */
Route::prefix('v1')
    ->name('api.v1.')
    // Limit by IP before the token is looked up, then per token and user (S-0913).
    ->middleware(['throttle:api-ip', 'auth:sanctum', 'access:self', GuardApiRequest::class, SetLocale::class, 'throttle:api'])
    ->group(function () {
        Route::get('me', [MeController::class, 'show'])->middleware('scope:core:read')->name('me');
        // S-1871: what the person chose for themselves. Name, address and password stay on their page.
        Route::patch('me', [MeController::class, 'update'])->middleware(['scope:core:write', 'throttle:30,1,me'])->name('me.update');
        Route::get('me/notifications', [NotificationController::class, 'preferences'])->middleware('scope:core:read')->name('me.notifications');
        Route::put('me/notifications', [NotificationController::class, 'prefer'])->middleware(['scope:core:write', 'throttle:30,1,me-notifications'])->name('me.notifications.update');
        Route::post('me/tour', [TourController::class, 'store'])->middleware('scope:core:write')->name('me.tour');

        // PRD-CORE-08: every group needs the read scope of its module as well.
        Route::get('search', [GlobalSearchController::class, 'index'])->middleware('scope:core:read')->name('search');

        // S-2044: every figure from one list; each asks for its own right and scope beside this one.
        Route::get('figures', [FigureController::class, 'index'])->middleware('scope:projects:read')->name('figures');
        Route::get('figures/values', [FigureController::class, 'values'])->middleware(['scope:projects:read', 'throttle:60,1,figures'])->name('figures.values');

        // S-1808, S-1809: each list needs the read scope of its module as well.
        Route::prefix('views')->name('views.')->controller(SavedViewController::class)->group(function () {
            Route::get('/', 'apiIndex')->middleware('scope:core:read')->name('index');
            Route::post('/', 'apiStore')->middleware('scope:core:write')->name('store');
            Route::put('{view}', 'apiUpdate')->middleware('scope:core:write')->whereUlid('view')->name('update');
            Route::put('{view}/tile', 'apiTile')->middleware('scope:core:write')->whereUlid('view')->name('tile');
            Route::delete('{view}', 'apiDestroy')->middleware('scope:core:write')->whereUlid('view')->name('destroy');
        });

        Route::get('notifications', [NotificationController::class, 'index'])->middleware('scope:core:read')->name('notifications.index');
        Route::post('notifications/read', [NotificationController::class, 'readAll'])->middleware('scope:core:write')->name('notifications.read-all');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'read'])->middleware('scope:core:write')->whereUlid('notification')->name('notifications.read');

        // S-1871: the state of the installation, for the company of the operator.
        Route::middleware('scope:core:admin')->controller(SystemController::class)->group(function () {
            Route::get('doctor', 'doctor')->middleware('permission:core.admin')->name('doctor.index');
            Route::post('doctor', 'check')->middleware(['permission:core.admin', 'throttle:6,1,doctor'])->name('doctor.store');
            Route::post('doctor/mail', 'mail')->middleware(['permission:core.admin', 'throttle:3,1,doctor-mail'])->name('doctor.mail');
            Route::get('license', 'license')->middleware('permission:core.license.manage')->name('license.show');
        });

        Route::get('sign-in-networks', [SignInNetworkController::class, 'show'])->middleware(['scope:core:admin', 'permission:core.settings.manage'])->name('sign_in_networks.index');

        Route::get('settings/{component}', [SettingsController::class, 'show'])
            ->middleware(['scope:core:admin', 'permission:core.settings.manage'])
            ->where('component', '[a-z][a-z0-9_]{1,40}')
            ->name('settings.show');
        Route::put('settings/{component}', [SettingsController::class, 'update'])
            ->middleware(['scope:core:admin', 'permission:core.settings.manage', 'throttle:60,1'])
            ->where('component', '[a-z][a-z0-9_]{1,40}')
            ->name('settings.update');

        // S-1870: the brand, the languages and the own words.
        Route::middleware(['scope:core:admin', 'permission:core.branding.manage'])->prefix('brand')->name('brand.')->controller(BrandController::class)->group(function () {
            Route::get('/', 'show')->name('edit');
            Route::middleware('throttle:20,1,brand')->group(function () {
                Route::put('/', 'update')->name('update');
                Route::post('logo', 'storeLogo')->name('logo.store');
                Route::delete('logo', 'destroyLogo')->name('logo.destroy');
                Route::post('icon', 'storeIcon')->name('icon.store');
                Route::delete('icon', 'destroyIcon')->name('icon.destroy');
            });
        });
        Route::middleware(['scope:core:admin', 'permission:core.strings.customize'])->prefix('languages')->controller(LanguageController::class)->where(['locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,4})?'])->group(function () {
            Route::name('languages.')->group(function () {
                Route::get('/', 'index')->name('index');
                Route::post('/', 'store')->name('store');
                Route::patch('{locale}', 'update')->name('update');
                Route::get('{locale}/export', 'export')->name('export');
                Route::post('{locale}/import', 'import')->middleware('throttle:10,1')->name('import');
            });
            Route::prefix('{locale}/strings')->name('strings.')->group(function () {
                Route::get('/', 'strings')->name('index');
                Route::put('/', 'keep')->name('update');
                Route::delete('/', 'reset')->name('destroy');
            });
        });

        // S-1787: the first questions about the company.
        Route::middleware(['scope:core:admin', 'permission:core.settings.manage'])->prefix('company')->name('company.')->controller(CompanyBasicsController::class)->group(function () {
            Route::get('/', 'show')->name('show');
            Route::patch('/', 'update')->name('update');
        });

        // S-1798: sample data for an empty company.
        Route::middleware(['scope:core:admin', 'permission:core.settings.manage'])->prefix('samples')->name('samples.')->controller(SampleController::class)->group(function () {
            Route::get('/', 'apiShow')->name('show');
            Route::post('/', 'apiStore')->middleware('throttle:10,1')->name('store');
            Route::delete('/', 'apiDestroy')->middleware('throttle:10,1')->name('destroy');
        });

        // PRD-INT-02, PRD-INT-06: what connects the company with other systems.
        Route::middleware(['scope:core:admin', 'permission:core.settings.manage'])->prefix('connections')->name('connections.')->controller(IntegrationController::class)->group(function () {
            Route::get('/', 'list')->name('index');
            // A provider lets people sign in, so adding one needs the administrator with a fresh password.
            Route::delete('providers/{provider}', 'removeProvider')->whereUlid('provider')->name('providers.destroy');
            Route::post('apps', 'addApp')->name('apps.store');
            Route::delete('apps/{app}', 'removeApp')->whereUlid('app')->name('apps.destroy');
            Route::post('webhooks', 'addWebhook')->name('webhooks.store');
            Route::put('webhooks/{webhook}', 'changeWebhook')->whereUlid('webhook')->name('webhooks.update');
            Route::post('webhooks/{webhook}/try', 'testWebhook')->whereUlid('webhook')->name('webhooks.try');
            Route::delete('webhooks/{webhook}', 'removeWebhook')->whereUlid('webhook')->name('webhooks.destroy');
            // BL-064: the incoming webhook address of the chat tool.
            Route::put('chat', 'setChat')->name('chat.set');
            Route::post('chat/try', 'testChat')->middleware('throttle:30,1')->name('chat.try');
            Route::delete('chat', 'removeChat')->name('chat.destroy');
        });

        Route::post('getting-started/skip', [GettingStartedController::class, 'skip'])
            ->middleware(['scope:core:admin', 'permission:core.settings.manage'])
            ->name('getting_started.skip');
        Route::post('getting-started/undo', [GettingStartedController::class, 'undo'])
            ->middleware(['scope:core:admin', 'permission:core.settings.manage'])
            ->name('getting_started.undo');

        // BL-004: the audit log of the tenant; the export needs its own permission.
        Route::get('audit', [AuditController::class, 'index'])
            ->middleware(['scope:core:admin', 'permission:core.audit.view'])
            ->name('audit.index');
        Route::get('audit/export', [AuditController::class, 'export'])
            ->middleware(['scope:core:admin', 'permission:core.audit.export', 'throttle:audit-export'])
            ->name('audit.export');
        Route::post('audit/verify', [AuditController::class, 'verify'])
            ->middleware(['scope:core:admin', 'permission:core.audit.view', 'throttle:audit-verify'])
            ->name('audit.verify');

        // BL-005: lift a sign-in lock after failed attempts.
        Route::post('users/{user}/unlock', [UserLockController::class, 'unlock'])
            ->middleware(['scope:core:admin', 'permission:core.users.manage', 'throttle:30,1'])
            ->whereUlid('user')
            ->name('users.unlock');

        // S-1793: the people of the company, as Admin > Users.
        Route::middleware(['scope:core:people', 'permission:core.users.manage'])->prefix('users')->name('users.')->controller(UserController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('{user}', 'show')->whereUlid('user')->name('show');
            Route::middleware('throttle:30,1')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::post('list', 'list')->name('list');
                Route::patch('{user}', 'update')->whereUlid('user')->name('update');
                Route::post('{user}/invite', 'invite')->whereUlid('user')->name('invite');
                Route::post('{user}/deactivate', 'deactivate')->whereUlid('user')->name('deactivate');
                Route::post('{user}/reactivate', 'reactivate')->whereUlid('user')->name('reactivate');
                Route::delete('{user}', 'destroy')->whereUlid('user')->name('destroy');
            });
        });

        // S-1855: departments, which give no rights.
        Route::middleware(['scope:core:people', 'permission:core.users.manage'])->prefix('departments')->name('departments.')->controller(DepartmentController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::middleware('throttle:60,1')->group(function () {
                Route::post('/', 'store')->name('store');
                Route::put('{department}', 'update')->whereUlid('department')->name('update');
                Route::delete('{department}', 'destroy')->whereUlid('department')->name('destroy');
            });
        });

        // S-1765, S-1766: the data of a person as a file, and the name removed after they left.
        Route::middleware(['scope:core:privacy', 'permission:core.data_requests.manage', 'throttle:10,1'])->prefix('users/{user}')->whereUlid('user')->name('users.')->group(function () {
            Route::get('data', [PersonDataController::class, 'export'])->name('data');
            Route::post('anonymize', [PersonDataController::class, 'anonymize'])->name('anonymize');
        });

        // S-1783: the same for somebody without an account, by address.
        Route::middleware(['scope:core:privacy', 'permission:core.data_requests.manage', 'throttle:10,1'])->prefix('outside-people')->name('outside_people.')->controller(ContactDataController::class)->group(function () {
            Route::post('data', 'export')->name('data');
            Route::post('remove', 'forget')->name('remove');
        });

        // S-1785: the roles of the company and what they may do, as Admin > Roles.
        Route::middleware(['scope:core:people', 'permission:core.roles.manage'])->controller(RoleController::class)->group(function () {
            Route::get('roles', 'index')->name('roles.index');
            Route::post('roles', 'store')->middleware('throttle:30,1')->name('roles.store');
            Route::patch('roles/{role}', 'update')->whereUlid('role')->middleware('throttle:30,1')->name('roles.update');
            Route::delete('roles/{role}', 'destroy')->whereUlid('role')->middleware('throttle:30,1')->name('roles.destroy');
            Route::patch('project-roles/{role}', 'updateProjectRole')->whereUlid('role')->middleware('throttle:30,1')->name('project_roles.update');
        });

        // BL-071: the modules of the tenant, as Admin > Modules.
        Route::get('modules', [ModuleApiController::class, 'index'])
            ->middleware(['scope:core:admin', 'permission:core.modules.manage'])
            ->name('modules.index');
        Route::post('modules/{module}/enable', [ModuleApiController::class, 'enable'])
            ->middleware(['scope:core:admin', 'permission:core.modules.manage', 'throttle:20,1'])
            ->where('module', '[a-z][a-z0-9_]{1,40}')
            ->name('modules.enable');
        Route::post('modules/{module}/disable', [ModuleApiController::class, 'disable'])
            ->middleware(['scope:core:admin', 'permission:core.modules.manage', 'throttle:20,1'])
            ->where('module', '[a-z][a-z0-9_]{1,40}')
            ->name('modules.disable');

        // BL-061: shared links mailed outside the allowed domains, and their revocation.
        Route::get('external-sharing', [ExternalSharingController::class, 'index'])
            ->middleware(['scope:core:admin', 'permission:core.settings.manage'])
            ->name('external_sharing.index');
        Route::post('external-sharing/revoke', [ExternalSharingController::class, 'revokeAll'])
            ->middleware(['scope:core:admin', 'permission:core.settings.manage', 'throttle:10,1'])
            ->name('external_sharing.revoke_all');
        Route::post('external-sharing/{link}/revoke', [ExternalSharingController::class, 'revoke'])
            ->middleware(['scope:core:admin', 'permission:core.settings.manage', 'throttle:30,1'])
            ->whereUlid('link')
            ->name('external_sharing.revoke');

        // S-1777: the addresses of the workspace. Which one is the main one only a person changes, with a fresh password.
        Route::middleware(['scope:core:admin', 'permission:core.settings.manage', 'throttle:20,1'])->prefix('addresses')->name('addresses.')->controller(AddressController::class)->whereUlid('address')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::post('/', 'store')->name('store');
            Route::post('{address}/check', 'check')->name('check');
            Route::delete('{address}', 'destroy')->name('destroy');
        });

        Route::post('files', [FileController::class, 'store'])
            ->middleware(['scope:core:write', 'permission:core.files.upload'])
            ->name('files.store');
        Route::get('files/{file}', [FileController::class, 'show'])
            ->middleware('scope:core:read')
            ->whereUlid('file')
            ->name('files.show');
    });

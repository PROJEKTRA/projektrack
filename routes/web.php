<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\PortalGate;
use App\Http\Controllers\AboutController;
use App\Http\Controllers\Admin\AddressController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\ContactDataController;
use App\Http\Controllers\Admin\DataResetController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\DoctorController;
use App\Http\Controllers\Admin\ExternalSharingController;
use App\Http\Controllers\Admin\IntegrationController;
use App\Http\Controllers\Admin\LanguageController;
use App\Http\Controllers\Admin\LicenseController;
use App\Http\Controllers\Admin\ModuleController;
use App\Http\Controllers\Admin\PersonDataController;
use App\Http\Controllers\Admin\PreviewController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SignInNetworkController;
use App\Http\Controllers\Admin\StringController;
use App\Http\Controllers\Admin\UpdateController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserTwoFactorController;
use App\Http\Controllers\Auth\OauthController;
use App\Http\Controllers\Auth\PasskeyController;
use App\Http\Controllers\Auth\SignUpController;
use App\Http\Controllers\Auth\SsoController;
use App\Http\Controllers\BrandFaviconController;
use App\Http\Controllers\BrandLogoController;
use App\Http\Controllers\CompanyBasicsController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\GettingStartedController;
use App\Http\Controllers\GlobalSearchController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SampleController;
use App\Http\Controllers\SavedViewController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\SharedLinkController;
use App\Http\Controllers\StringBundleController;
use App\Http\Controllers\TourController;
use App\Http\Middleware\DataResetEnabled;
use App\Http\Middleware\KeepFlash;
use App\Http\Middleware\OperatorOnly;
use App\Http\Middleware\RequireGivenConfirmation;
use App\Http\Middleware\SignUpHost;
use App\SharedLinks\SharedLinks;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * Deny by default: every route carries "permission:<key>" (or a "can:" policy
 * check) or an explicit "access:public" / "access:self" marker. The route test
 * in tests/Feature/Security/RouteAuthorizationTest.php enforces this.
 */

// Resolved strings per language chain (S-0916). Shipped strings are not secret and
// sign-in pages need them, so the bundle is public and runs without a session.
Route::get('strings/{chain}/{version}.json', StringBundleController::class)
    ->where(['chain' => '[A-Za-z.-]+', 'version' => '[a-f0-9]{16}'])
    ->withoutMiddleware('web')
    ->middleware('access:public')
    ->name('strings.bundle');

// With the texts of the modules, which tell what the installation has: signed-in people only (BL-033).
Route::get('strings/signed-in/{chain}/{version}.json', StringBundleController::class)
    ->where(['chain' => '[A-Za-z.-]+', 'version' => '[a-f0-9]{16}'])
    ->defaults('modules', true)
    ->middleware(['auth', 'access:self', KeepFlash::class])
    ->name('strings.signed_in');

// The texts of the portal, for accounts of customers (S-1970).
Route::get('strings/portal/{chain}/{version}.json', StringBundleController::class)
    ->where(['chain' => '[A-Za-z.-]+', 'version' => '[a-f0-9]{16}'])
    ->defaults('modules', false)
    ->defaults('portal', true)
    ->middleware(['auth', 'access:portal', KeepFlash::class])
    ->name('strings.portal');

// No public landing page: the root sends visitors straight to sign-in or the dashboard.
Route::get('/', fn (Request $request): RedirectResponse => app(PortalGate::class)->visitor($request) === null ? to_route('dashboard') : redirect(PortalGate::start()))->middleware('access:public')->name('home');

Route::middleware(['auth', 'verified', 'access:self'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
});

// S-1713: the guided first setup, for who may set the company up.
Route::middleware(['auth', 'verified', 'permission:core.settings.manage'])->group(function () {
    Route::get('setup', SetupController::class)->name('setup');
    // S-1798: sample data for an empty company.
    Route::post('setup/samples', [SampleController::class, 'store'])->middleware('throttle:10,1')->name('setup.samples.store');
    Route::delete('setup/samples', [SampleController::class, 'destroy'])->middleware('throttle:10,1')->name('setup.samples.destroy');
    // S-1787: they decide the taxes on documents, so they ask for a fresh password like the settings.
    Route::middleware(RequirePassword::class)->controller(CompanyBasicsController::class)->group(function () {
        Route::get('setup/basics', 'edit')->name('setup.basics');
        Route::put('setup/basics', 'update')->name('setup.basics.update');
    });
});

// Skip a step of "Getting started" for the tenant, or undo that (S-0936): tenant admins only.
Route::middleware(['auth', 'verified', 'permission:core.settings.manage', 'throttle:60,1'])->group(function () {
    Route::post('dashboard/steps/skip', [GettingStartedController::class, 'skip'])->name('dashboard.steps.skip');
    Route::post('dashboard/steps/undo', [GettingStartedController::class, 'undo'])->name('dashboard.steps.undo');
});

// S-1743: wiping the company's data. Off unless the operator switched it on; checked before sign-in.
// Sensitive: a confirmation of its own, at most five minutes old (S-1712).
Route::middleware([DataResetEnabled::class, 'auth', 'verified', 'can:reset-company-data', RequirePassword::class, 'sensitive:data_reset,keep'])->group(function () {
    Route::get('admin/data-reset', [DataResetController::class, 'show'])->name('admin.data_reset.show');
    Route::post('admin/data-reset/preview', [DataResetController::class, 'preview'])->middleware('throttle:20,1')->name('admin.data_reset.preview');
});

// User administration. Opening it needs a recent confirmation (the grace period); every change of
// people and their roles asks again, each time (S-1712).
Route::middleware(['auth', 'verified', 'permission:core.users.manage'])->group(function () {
    Route::get('admin/users', [UserController::class, 'index'])->middleware(RequirePassword::class)->name('admin.users.index');
    Route::post('admin/users', [UserController::class, 'store'])->middleware([RequirePassword::class, 'sensitive:users,ordinary', 'throttle:30,1'])->name('admin.users.store');
    // Many people from a file (S-1801): the check only looks, so it asks for nothing.
    Route::post('admin/users/list/check', [UserController::class, 'checkList'])->middleware([RequirePassword::class, 'throttle:30,1'])->name('admin.users.list.check');
    Route::post('admin/users/list', [UserController::class, 'storeList'])->middleware([RequirePassword::class, 'sensitive:users', 'throttle:10,1'])->name('admin.users.list');
    Route::put('admin/users/{user}', [UserController::class, 'update'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users'])->name('admin.users.update');
    // Leavers (BL-033): no sign-in, sessions and tokens end, the data stays.
    // Skills and languages give no rights: no further confirmation (S-1813).
    Route::put('admin/users/{user}/words', [UserController::class, 'describe'])->whereUlid('user')->middleware([RequirePassword::class, 'throttle:60,1'])->name('admin.users.words');
    Route::put('admin/users/{user}/days', [UserController::class, 'employ'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:60,1'])->name('admin.users.days');
    Route::post('admin/users/{user}/deactivate', [UserController::class, 'deactivate'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:30,1'])->name('admin.users.deactivate');
    Route::post('admin/users/{user}/reactivate', [UserController::class, 'reactivate'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:30,1'])->name('admin.users.reactivate');
    // Lift a sign-in lock after failed attempts (BL-005).
    Route::post('admin/users/{user}/unlock', [UserController::class, 'unlock'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:30,1'])->name('admin.users.unlock');
    Route::post('admin/users/{user}/invite', [UserController::class, 'reinvite'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:30,1'])->name('admin.users.invite');
    Route::post('admin/users/{user}/password-link', [UserController::class, 'passwordLink'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:30,1'])->name('admin.users.password_link');
    Route::post('admin/users/{user}/password', [UserController::class, 'setPassword'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:30,1'])->name('admin.users.set_password');
    Route::delete('admin/users/{user}', [UserController::class, 'destroy'])->whereUlid('user')->middleware([RequirePassword::class, 'sensitive:users', 'throttle:30,1'])->name('admin.users.destroy');
    // Being in a department gives no right (S-1855); its head may see the utilization of its people (S-2036), so a change asks for the password every time.
    Route::middleware([RequirePassword::class, 'throttle:60,1'])->prefix('admin/departments')->name('admin.departments.')->controller(DepartmentController::class)->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->middleware('sensitive:users')->name('store');
        Route::put('{department}', 'update')->whereUlid('department')->middleware('sensitive:users')->name('update');
        Route::delete('{department}', 'destroy')->whereUlid('department')->middleware('sensitive:users')->name('destroy');
    });
    Route::delete('users/{user}/two-factor', [UserTwoFactorController::class, 'destroy'])
        ->middleware([RequirePassword::class, 'sensitive:users'])
        ->name('users.two-factor.reset');
});

// Look at the program as a role or a person sees it (S-1786).
Route::middleware(['auth', 'verified', 'permission:core.roles.manage', RequirePassword::class, 'throttle:30,1'])->controller(PreviewController::class)->group(function () {
    Route::post('admin/roles/{role}/preview', 'role')->whereUlid('role')->name('preview.role');
    Route::post('admin/users/{user}/preview', 'person')->whereUlid('user')->name('preview.person');
});
// Ending asks for no right: the preview has taken it.
Route::delete('preview', [PreviewController::class, 'destroy'])->middleware(['auth', 'access:self'])->name('preview.destroy');

// Roles and their rights (S-1785).
Route::middleware(['auth', 'verified', 'permission:core.roles.manage', RequirePassword::class])->controller(RoleController::class)->group(function () {
    Route::get('admin/roles', 'index')->name('admin.roles.index');
    Route::get('admin/roles/{role}', 'show')->whereUlid('role')->name('admin.roles.show');
    Route::post('admin/roles', 'store')->middleware(['sensitive:roles', 'throttle:30,1'])->name('admin.roles.store');
    Route::patch('admin/roles/{role}', 'update')->whereUlid('role')->middleware(['sensitive:roles', 'throttle:30,1'])->name('admin.roles.update');
    Route::delete('admin/roles/{role}', 'destroy')->whereUlid('role')->middleware(['sensitive:roles', 'throttle:30,1'])->name('admin.roles.destroy');
    Route::patch('admin/project-roles/{role}', 'updateProjectRole')->whereUlid('role')->middleware(['sensitive:roles', 'throttle:30,1'])->name('admin.project_roles.update');
});

// Languages of the tenant (S-0921): offer or withdraw, copy into an own language, export and import.
Route::middleware(['auth', 'verified', 'permission:core.strings.customize'])
    ->prefix('admin/languages')
    ->name('admin.languages.')
    ->controller(LanguageController::class)
    ->where(['locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,4})?'])
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('/', 'store')->name('store');
        Route::patch('{locale}', 'update')->name('update');
        Route::get('{locale}/export', 'export')->name('export');
        Route::post('{locale}/import', 'import')->middleware('throttle:10,1')->name('import');
    });

// Own texts for any string of a language (S-0918).
Route::middleware(['auth', 'verified', 'permission:core.strings.customize'])
    ->prefix('admin/languages/{locale}/strings')
    ->name('admin.strings.')
    ->controller(StringController::class)
    ->where(['locale' => '[A-Za-z]{2,3}(-[A-Za-z0-9]{2,4})?'])
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::put('/', 'update')->name('update');
        Route::delete('/', 'destroy')->name('destroy');
    });

// Settings declared by the core and enabled modules (S-0912).
// They hold the bank account on invoices, so they ask for a fresh password. A new secret or a longer
// grace period asks again (S-1712).
Route::middleware(['auth', 'verified', 'permission:core.settings.manage', RequirePassword::class])
    ->prefix('admin/settings')
    ->name('admin.settings.')
    ->controller(SettingsController::class)
    ->where(['component' => '[a-z][a-z0-9_]{1,40}'])
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::put('{component}', 'update')->middleware('sensitive:settings,settings')->name('update');
    });

// Admin > External sharing (BL-061): links that went outside the allowed domains, and their revocation.
Route::middleware(['auth', 'verified', 'permission:core.settings.manage'])
    ->prefix('admin/external-sharing')
    ->name('admin.external_sharing.')
    ->controller(ExternalSharingController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('revoke', 'revokeAll')->middleware('throttle:10,1')->name('revoke_all');
        Route::post('{link}/revoke', 'revoke')->whereUlid('link')->middleware('throttle:30,1')->name('revoke');
    });

// A company opens its workspace by itself (S-1776): only at the domain of the sign-up, see ResolveTenant.
Route::middleware(['access:public', SignUpHost::class])->prefix('signup')->controller(SignUpController::class)->group(function () {
    Route::get('/', 'create')->middleware('throttle:60,1')->name('signup');
    Route::post('/', 'store')->middleware('throttle:sign-up')->name('signup.store');
    Route::get('{signUp}/{token}', 'show')->whereUlid('signUp')->whereAlphaNumeric('token')->middleware('throttle:60,1')->name('signup.confirm');
    Route::post('{signUp}/{token}', 'confirm')->whereUlid('signUp')->whereAlphaNumeric('token')->middleware('throttle:sign-up')->name('signup.open');
});

// Admin > Address (S-1777): links in mails lead to the main address, so it asks for a fresh password.
Route::middleware(['auth', 'verified', 'permission:core.settings.manage', RequirePassword::class])->prefix('admin/addresses')->name('admin.addresses.')->controller(AddressController::class)->whereUlid('address')->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('/', 'store')->middleware('throttle:20,1')->name('store');
    Route::post('{address}/check', 'check')->middleware('throttle:5,1')->name('check');
    Route::post('{address}/primary', 'primary')->middleware(['sensitive:addresses', 'throttle:20,1'])->name('primary');
    Route::delete('{address}', 'destroy')->middleware('throttle:20,1')->name('destroy');
});

// Admin > Sign-in networks (S-1883).
Route::middleware(['auth', 'verified', 'permission:core.settings.manage', RequirePassword::class])->prefix('admin/sign-in-networks')->name('admin.sign_in_networks.')->controller(SignInNetworkController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::put('/', 'update')->middleware(['sensitive:sign_in_networks', 'throttle:20,1,sign-in-networks'])->name('update');
});

// The data of somebody outside the company, by address (S-1783). Posts only: an address does not belong into a page address.
Route::middleware(['auth', 'verified', 'permission:core.data_requests.manage', RequirePassword::class])->prefix('admin/outside-people')->name('admin.outside_people.')->controller(ContactDataController::class)->group(function () {
    // Asked here, not only at the export: that one writes no session, so the question could not lead back.
    Route::get('/', 'show')->middleware(RequireGivenConfirmation::class)->name('show');
    Route::post('find', 'find')->middleware('throttle:30,1')->name('find');
    Route::post('data', 'export')->middleware([RequireGivenConfirmation::class, 'throttle:10,1', KeepFlash::class])->name('data');
    Route::post('remove', 'forget')->middleware(['sensitive:users', 'throttle:10,1'])->name('remove');
});

// The data of a person: as a file, and the name removed after they left (S-1765, S-1766).
Route::middleware(['auth', 'verified', 'permission:core.data_requests.manage', RequirePassword::class])->prefix('admin/users/{user}')->whereUlid('user')->name('admin.users.')->controller(PersonDataController::class)->group(function () {
    Route::get('data', 'show')->middleware(RequireGivenConfirmation::class)->name('data');
    // A form post, so a link on another site cannot start an export (SEC-34).
    Route::post('data', 'export')->middleware([RequireGivenConfirmation::class, 'throttle:10,1', KeepFlash::class])->name('data.export');
    Route::post('anonymize', 'anonymize')->middleware(['sensitive:users', 'throttle:10,1'])->name('anonymize');
});

// Admin > Security > Audit (BL-004): browse and check the audit log; the export needs its own permission.
Route::middleware(['auth', 'verified'])->prefix('admin/audit')->name('admin.audit.')->controller(AuditController::class)->group(function () {
    Route::get('/', 'index')->middleware('permission:core.audit.view')->name('index');
    // A form post, so a link on another site cannot start an export (SEC-34).
    Route::post('export', 'export')->middleware(['permission:core.audit.export', 'throttle:audit-export', KeepFlash::class])->name('export');
    Route::post('verify', 'verify')->middleware(['permission:core.audit.view', 'throttle:audit-verify'])->name('verify');
});

// Admin > System > Doctor (S-0988): last report of projektrack doctor, check again.
Route::middleware(['auth', 'verified', 'permission:core.admin'])->group(function () {
    Route::get('admin/doctor', [DoctorController::class, 'index'])->name('admin.doctor.index');
    Route::post('admin/doctor', [DoctorController::class, 'store'])->middleware('throttle:6,1')->name('admin.doctor.store');
    Route::post('admin/doctor/mail', [DoctorController::class, 'mail'])->middleware('throttle:3,1')->name('admin.doctor.mail');
});

// Admin > Updates (S-1876, S-1877): of the whole installation, so everybody but the operator gets a 404, also instead of the question for the password.
Route::middleware(['auth', 'verified', 'permission:core.admin', OperatorOnly::class])->prefix('admin/updates')->name('admin.updates.')->controller(UpdateController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('look', 'look')->middleware([RequirePassword::class, 'sensitive:updates.look', 'throttle:10,1'])->name('look');
    Route::post('check', 'check')->middleware('throttle:10,1')->name('check');
    Route::get('progress', 'progress')->middleware('throttle:60,1')->name('progress');
    // Each changes the installation for everybody: a fresh password, asked for this step alone.
    Route::post('start', 'start')->middleware([RequirePassword::class, 'sensitive:updates.start', 'throttle:5,1'])->name('start');
    Route::post('withdraw', 'withdraw')->middleware('throttle:10,1')->name('withdraw');
    Route::post('key', 'key')->middleware([RequirePassword::class, 'sensitive:updates.key', 'throttle:5,1'])->name('key');
    Route::post('confirm', 'confirm')->middleware([RequirePassword::class, 'sensitive:updates.confirm', 'throttle:10,1'])->name('confirm');
});

// Admin > Modules (BL-071): switch modules of the tenant on and off, behind a fresh password.
Route::middleware(['auth', 'verified', 'permission:core.modules.manage', RequirePassword::class])->prefix('admin/modules')->name('admin.modules.')->controller(ModuleController::class)->group(function () {
    Route::get('/', 'index')->name('index');
    Route::post('{module}/enable', 'enable')->where('module', '[a-z][a-z0-9_]{1,40}')->middleware('throttle:20,1')->name('enable');
    Route::post('{module}/disable', 'disable')->where('module', '[a-z][a-z0-9_]{1,40}')->middleware('throttle:20,1')->name('disable');
});

// Admin > License (S-0976): the license of the installation, behind a fresh password.
Route::middleware(['auth', 'verified', 'permission:core.license.manage', RequirePassword::class])->group(function () {
    Route::get('admin/license', [LicenseController::class, 'show'])->name('admin.license.show');
    Route::post('admin/license', [LicenseController::class, 'store'])->middleware('throttle:6,1')->name('admin.license.store');
    Route::post('admin/license/trial', [LicenseController::class, 'trial'])->middleware('throttle:6,1')->name('admin.license.trial');
});

// Brand (S-0911): the tenant's brand profile, its logo (also before sign-in) and About.
Route::middleware(['auth', 'verified', 'permission:core.branding.manage'])->group(function () {
    Route::get('admin/brand', [BrandController::class, 'edit'])->name('admin.brand.edit');
    Route::post('admin/brand', [BrandController::class, 'update'])->middleware('throttle:20,1')->name('admin.brand.update');
});
Route::get('brand/logo/{version}', BrandLogoController::class)
    ->middleware(['access:public', 'throttle:120,1'])
    ->whereUlid('version')
    ->name('brand.logo');
Route::get('brand/favicon/{version}', BrandFaviconController::class)
    ->middleware(['access:public', 'throttle:120,1'])
    ->whereUlid('version')
    ->name('brand.favicon');
Route::get('about', AboutController::class)->middleware(['auth', 'verified', 'access:self'])->name('about');
// The command palette (PRD-CORE-08): each group checks the rights of the person itself.
Route::get('search', GlobalSearchController::class)->middleware(['auth', 'verified', 'access:self', 'throttle:120,1', KeepFlash::class])->name('search');
Route::get('help', HelpController::class)->middleware(['auth', 'verified', 'access:self', KeepFlash::class])->name('help');

// Lists and boards under a name (S-1808, S-1809): each list asks for the rights of the person itself.
Route::middleware(['auth', 'verified', 'access:self', 'throttle:120,1'])->prefix('views')->name('views.')->controller(SavedViewController::class)->group(function () {
    Route::post('/', 'store')->name('store');
    Route::get('{view}', 'open')->whereUlid('view')->name('open');
    Route::put('{view}', 'update')->whereUlid('view')->name('update');
    Route::put('{view}/tile', 'tile')->whereUlid('view')->name('tile');
    Route::delete('{view}', 'destroy')->whereUlid('view')->name('destroy');
});

// Uploads and signed downloads (S-0909). A download link is signed, expires and
// is bound to the user it was made for (FileController::download).
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('files', [FileController::class, 'store'])
        ->middleware(['permission:core.files.upload', 'throttle:30,1'])
        ->name('files.store');
    Route::get('files/{file}', [FileController::class, 'download'])
        ->middleware(['access:self', 'signed'])
        ->whereUlid('file')
        ->name('files.download');
});

// Shared links (S-0987): one object for people outside the instance. Public,
// limited per address and per link; the token is the only key.
Route::middleware(['access:public', 'throttle:shared-links'])
    ->prefix('s/{token}')
    ->where(['token' => SharedLinks::PATTERN])
    ->name('shared.')
    ->controller(SharedLinkController::class)
    ->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'unlock')->middleware('throttle:shared-links-unlock')->name('unlock');
        Route::match(['get', 'post'], '{action}', 'action')->where('action', '[a-z_]{1,40}')->name('action');
    });

// S-1714: the person finished or skipped the product tour.
Route::post('me/tour', TourController::class)->middleware(['auth', 'verified', 'access:self', 'throttle:30,1', KeepFlash::class])->name('tour.seen');

// The signed-in user's notifications (S-0912).
Route::middleware(['auth', 'verified', 'access:self'])
    ->prefix('notifications')
    ->name('notifications.')
    ->controller(NotificationController::class)
    ->group(function () {
        Route::get('/', 'index')->name('index');
        Route::post('read', 'readAll')->name('read-all');
        Route::post('{notification}/open', 'open')->whereUlid('notification')->name('open');
    });

// Sign-in with an account elsewhere (PRD-INT-06). The answer comes as a link of the provider.
Route::middleware(['access:public', 'throttle:30,1'])->prefix('sso')->name('sso.')->controller(SsoController::class)->group(function () {
    Route::get('{provider}/callback', 'callback')->whereUlid('provider')->name('callback');
    Route::get('{provider}', 'start')->middleware('guest')->whereUlid('provider')->name('start');
});
// Sign-in and confirmation with a passkey (S-1802). The questions are kept in the session, so none of these is KeepFlash.
Route::controller(PasskeyController::class)->name('passkey.')->group(function () {
    Route::middleware(['access:public', 'guest'])->group(function () {
        Route::post('passkey/options', 'options')->middleware('throttle:passkey-question')->name('options');
        Route::post('passkey', 'store')->middleware('throttle:login')->name('store');
    });
    Route::middleware(['auth', 'access:self', 'throttle:20,1'])->group(function () {
        Route::post('user/confirm-passkey/options', 'confirmOptions')->name('confirm.options');
        Route::post('user/confirm-passkey', 'confirm')->name('confirm');
    });
});
Route::middleware(['auth', 'verified', 'access:self'])->name('sso.')->controller(SsoController::class)->group(function () {
    // Linking another way to sign in asks each time (S-1712); it is a link, so "once".
    Route::get('settings/accounts/{provider}/connect', 'connect')->whereUlid('provider')->middleware([RequirePassword::class, 'sensitive:accounts,once', 'throttle:30,1'])->name('connect');
    Route::delete('settings/accounts/{identity}', 'disconnect')->whereUlid('identity')->middleware(RequirePassword::class)->name('disconnect');
});

// OAuth 2.0 for apps (PRD-INT-02): the person decides on a page, the app fetches its tokens without a session.
Route::middleware(['auth', 'verified', 'access:self', 'cache.headers:no_store;private'])->prefix('oauth')->name('oauth.')->controller(OauthController::class)->group(function () {
    Route::get('authorize', 'ask')->name('authorize');
    Route::post('authorize', 'decide')->middleware('throttle:30,1')->name('decide');
});
Route::withoutMiddleware('web')->middleware(['access:public', 'throttle:60,1'])->prefix('oauth')->name('oauth.')->controller(OauthController::class)->group(function () {
    Route::post('token', 'token')->name('token');
    Route::post('revoke', 'revoke')->name('revoke');
});

// Admin > Connections: keys to the company from outside, behind a fresh password; every change of a
// key, secret or address asks again (S-1712).
Route::middleware(['auth', 'verified', 'permission:core.settings.manage', RequirePassword::class])->prefix('admin/integrations')->name('admin.integrations.')->controller(IntegrationController::class)->group(function () {
    Route::get('/', 'index')->middleware('cache.headers:no_store;private')->name('index');
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('providers', 'storeProvider')->middleware('sensitive:integrations')->name('providers.store');
        Route::delete('providers/{provider}', 'destroyProvider')->whereUlid('provider')->middleware('sensitive:integrations')->name('providers.destroy');
        Route::post('apps', 'storeApp')->middleware('sensitive:integrations')->name('apps.store');
        Route::delete('apps/{app}', 'destroyApp')->whereUlid('app')->middleware('sensitive:integrations')->name('apps.destroy');
        Route::post('webhooks', 'storeWebhook')->middleware('sensitive:integrations')->name('webhooks.store');
        Route::put('webhooks/{webhook}', 'updateWebhook')->whereUlid('webhook')->middleware('sensitive:integrations')->name('webhooks.update');
        Route::post('webhooks/{webhook}/try', 'tryWebhook')->whereUlid('webhook')->name('webhooks.try');
        Route::delete('webhooks/{webhook}', 'destroyWebhook')->whereUlid('webhook')->middleware('sensitive:integrations')->name('webhooks.destroy');
        Route::put('chat', 'storeChat')->middleware('sensitive:integrations')->name('chat.store');
        Route::post('chat/try', 'tryChat')->name('chat.try');
        Route::delete('chat', 'destroyChat')->middleware('sensitive:integrations')->name('chat.destroy');
    });
});

require __DIR__.'/settings.php';

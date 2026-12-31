<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Http\Controllers\Settings\ApiTokenController;
use App\Http\Controllers\Settings\AppController;
use App\Http\Controllers\Settings\AppearanceController;
use App\Http\Controllers\Settings\NewAuthenticatorAppController;
use App\Http\Controllers\Settings\NotificationSettingsController;
use App\Http\Controllers\Settings\PasskeyController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SessionController;
use App\Http\Controllers\Settings\StartController;
use App\Http\Middleware\RequireGivenConfirmation;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

// Own account only: every route here acts on the signed-in user.
Route::middleware(['auth', 'access:self'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->middleware('throttle:30,1')->name('profile.update');

    // The first page of an invited person (S-1790).
    Route::get('start', [StartController::class, 'edit'])->name('start.edit');
    Route::patch('start', [StartController::class, 'update'])->middleware('throttle:30,1')->name('start.update');
    Route::post('start/skip', [StartController::class, 'skip'])->middleware('throttle:30,1')->name('start.skip');
});

Route::middleware(['auth', 'verified', 'access:self'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->middleware('throttle:6,1')->name('profile.destroy');

    // Accounts a person signs in with, and apps that act for them (PRD-INT-02, PRD-INT-06).
    Route::get('settings/apps', [AppController::class, 'index'])->name('settings.apps');
    Route::delete('settings/apps/{app}', [AppController::class, 'withdraw'])->whereUlid('app')->name('settings.apps.withdraw');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        // Asked when the page opens, not in the middle of its forms: password, new phone, passkeys and sessions (S-2150).
        ->middleware([RequirePassword::class, RequireGivenConfirmation::class])
        ->name('security.edit');

    // Sign out every other session (S-0903).
    Route::delete('settings/sessions', [SessionController::class, 'destroy'])
        ->middleware([RequirePassword::class, RequireGivenConfirmation::class])
        ->name('sessions.destroy');

    // Sign out one session of the list, named by its keyed hash (BL-006).
    Route::delete('settings/sessions/{session}', [SessionController::class, 'destroyOne'])
        ->where('session', '[a-f0-9]{64}')
        ->middleware([RequirePassword::class, RequireGivenConfirmation::class, 'throttle:30,1'])
        ->name('sessions.destroy-one');

    Route::put('settings/password', [SecurityController::class, 'update'])
        // The page asks already; the form alone is not a way around it (SEC-57).
        ->middleware([RequirePassword::class, 'throttle:6,1'])
        ->name('user-password.update');

    // Two-factor sign-in on a new phone (BL-077): start, QR code, finish.
    Route::middleware([RequirePassword::class, 'throttle:30,1', 'cache.headers:no_store;private'])->group(function () {
        Route::post('settings/two-factor/new-app', [NewAuthenticatorAppController::class, 'store'])->name('two-factor.new-app.store');
        Route::get('settings/two-factor/new-app', [NewAuthenticatorAppController::class, 'show'])->name('two-factor.new-app.show');
        Route::put('settings/two-factor/new-app', [NewAuthenticatorAppController::class, 'update'])->name('two-factor.new-app.update');
    });

    // Own passkeys (S-1802): making one asks each time, since it opens the account from then on. The library binds {passkey} itself.
    Route::middleware([RequirePassword::class, 'throttle:30,1'])->prefix('settings/passkeys')->name('passkeys.')->controller(PasskeyController::class)->group(function () {
        Route::post('start', 'start')->middleware('sensitive:passkeys')->name('start');
        Route::post('/', 'store')->name('store');
        Route::put('{key}', 'update')->whereUlid('key')->name('update');
        Route::delete('{key}', 'destroy')->whereUlid('key')->middleware(RequireGivenConfirmation::class)->name('destroy');
    });

    // Personal access tokens for the REST API (S-0913).
    Route::middleware('permission:core.api_tokens.manage')->group(function () {
        // no-store: the page may show a new token's secret once.
        Route::get('settings/api-tokens', [ApiTokenController::class, 'index'])->middleware('cache.headers:no_store;private')->name('api-tokens.index');
        Route::post('settings/api-tokens', [ApiTokenController::class, 'store'])
            ->middleware([RequirePassword::class, 'sensitive:api_tokens,token', 'throttle:10,1'])
            ->name('api-tokens.store');
        Route::delete('settings/api-tokens/{token}', [ApiTokenController::class, 'destroy'])
            ->whereUlid('token')
            ->name('api-tokens.destroy');
    });

    // E-mail per notification type (S-0912).
    Route::get('settings/notifications', [NotificationSettingsController::class, 'edit'])->name('notification-settings.edit');
    Route::put('settings/notifications', [NotificationSettingsController::class, 'update'])->name('notification-settings.update');

    Route::get('settings/appearance', [AppearanceController::class, 'edit'])->name('appearance.edit');
    Route::put('settings/appearance', [AppearanceController::class, 'update'])->name('appearance.update');
});

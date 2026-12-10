<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\TwoFactor;

use App\Auth\ConfirmedIdentity;
use App\Authorization\TwoFactorRequirement;
use App\Models\User;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication as FortifyDisable;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication as FortifyEnable;
use Laravel\Fortify\Contracts\TwoFactorDisabledResponse;
use Laravel\Fortify\Contracts\TwoFactorEnabledResponse;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticationController as FortifyController;

/**
 * Switching two-factor on or off needs the password, or a code, in the request
 * itself: with a recent confirmation alone, whoever took over a session could
 * enroll an app of their own and take the account with it (SEC-61).
 */
class TwoFactorController extends FortifyController
{
    /** The setup this session started, and when (App\Http\Middleware\HideTwoFactorSecret). */
    private const string SESSION_KEY = 'two_factor.setup';

    public const int SETUP_SECONDS = 600;

    /**
     * Whether this session started the unconfirmed setup of the user, a short
     * time ago. One left behind by another session would otherwise let a stolen
     * session finish it without the password.
     */
    public static function startedHere(User $user, Session $session): bool
    {
        $setup = $session->get(self::SESSION_KEY);

        return is_array($setup) && is_int($setup['started'] ?? null)
            && ($setup['secret'] ?? null) === NewAuthenticatorApp::fingerprint($user)
            && now()->getTimestamp() - $setup['started'] <= self::SETUP_SECONDS;
    }

    public function store(Request $request, FortifyEnable $enable): TwoFactorEnabledResponse
    {
        // Not "code": Laravel keeps passwords out of the old input by their field name.
        $this->confirmIdentity($request, 'current_password');

        // Always a new secret: one of an earlier setup may have been read by someone else.
        $request->merge(['force' => true]);
        $response = parent::store($request, $enable);

        $user = $request->user();
        if ($user instanceof User) {
            $request->session()->put(self::SESSION_KEY, ['secret' => NewAuthenticatorApp::fingerprint($user), 'started' => now()->getTimestamp()]);
        }

        return $response;
    }

    public function destroy(Request $request, FortifyDisable $disable): TwoFactorDisabledResponse
    {
        $user = $request->user();

        // No code is used up for a setup never confirmed, or where a role forbids it (the action says so).
        if ($user instanceof User && $user->hasEnabledTwoFactorAuthentication() && ! app(TwoFactorRequirement::class)->isRequired($user)) {
            $this->confirmIdentity($request, 'code');
        }

        return parent::destroy($request, $disable);
    }

    private function confirmIdentity(Request $request, string $field): void
    {
        $request->validate([$field => ['bail', 'required', 'string', new ConfirmedIdentity]]);
    }
}

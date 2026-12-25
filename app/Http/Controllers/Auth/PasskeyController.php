<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Auth;

use App\Audit\AuditLog;
use App\Auth\Passkeys\Passkeys;
use App\Auth\TwoFactor\TwoFactorLoginRequest;
use App\Authorization\TwoFactorRequirement;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

/** Signing in with a passkey instead of password and code, and confirming who one is with it (S-1802). */
class PasskeyController extends Controller
{
    public function __construct(private readonly Passkeys $passkeys, private readonly AuditLog $audit, private readonly TwoFactorRequirement $requirement) {}

    public function options(Request $request): JsonResponse
    {
        return new JsonResponse($this->passkeys->ask($request, 'sign_in'));
    }

    public function store(Request $request): RedirectResponse
    {
        $passkey = $this->passkeys->verify($request, 'sign_in');
        $user = $passkey->owner()->firstOrFail();
        // A store may have copied it to another device: where the role asks for a second factor, that is one factor only (PK-1).
        if ($passkey->copied() && $user->hasEnabledTwoFactorAuthentication() && $this->requirement->isRequired($user)) {
            $request->session()->put(['login.id' => $user->id, 'login.remember' => false, TwoFactorLoginRequest::STARTED => now()->getTimestamp()]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return redirect()->route('two-factor.login');
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $this->audit->record('auth.passkey_used', $user, [], $user);

        return redirect()->intended(route('dashboard'));
    }

    public function confirmOptions(Request $request): JsonResponse
    {
        return new JsonResponse($this->passkeys->ask($request, 'confirm', $this->currentUser($request)));
    }

    public function confirm(Request $request): PasswordConfirmedResponse
    {
        $user = $this->currentUser($request);
        $this->passkeys->verify($request, 'confirm', $user);
        $request->session()->put('auth.password_confirmed_at', now()->getTimestamp());
        $this->audit->record('auth.identity_confirmed', $user, ['method' => 'passkey'], $user);

        return app(PasswordConfirmedResponse::class);
    }
}

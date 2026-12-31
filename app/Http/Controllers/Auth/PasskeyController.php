<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Auth;

use App\Audit\AuditLog;
use App\Auth\Confirmation;
use App\Auth\Passkeys\Passkeys;
use App\Auth\TwoFactor\TwoFactorLoginRequest;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;

/** Signing in with a passkey instead of password and code, and confirming who one is with it (S-1802). */
class PasskeyController extends Controller
{
    public function __construct(private readonly Passkeys $passkeys, private readonly AuditLog $audit) {}

    public function options(Request $request): JsonResponse
    {
        return new JsonResponse($this->passkeys->ask($request, 'sign_in'));
    }

    public function store(Request $request, Confirmation $confirmation): RedirectResponse
    {
        [$user, $passkey] = $this->passkeys->verify($request, 'sign_in');
        if (! Passkeys::isBoth($passkey, $user)) {
            $this->audit->record('auth.passkey_used', $user, ['code_asked' => true], $user);
            $request->session()->regenerate();
            $request->session()->put(['login.id' => $user->id, 'login.remember' => false, TwoFactorLoginRequest::STARTED => now()->getTimestamp()]);
            TwoFactorAuthenticationChallenged::dispatch($user);

            return redirect()->route('two-factor.login');
        }
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $this->audit->record('auth.passkey_used', $user, [], $user);
        $confirmation->signedIn($request->session(), $user);

        return redirect()->intended(route('dashboard'));
    }

    public function confirmOptions(Request $request): JsonResponse
    {
        return new JsonResponse($this->passkeys->ask($request, 'confirm', $this->currentUser($request)));
    }

    public function confirm(Request $request): PasswordConfirmedResponse
    {
        $user = $this->currentUser($request);
        [, $passkey] = $this->passkeys->verify($request, 'confirm', $user);
        if (! Passkeys::isBoth($passkey, $user)) {
            throw ValidationException::withMessages(['credential' => __('core:passkeys.failed')]);
        }
        $request->session()->put('auth.password_confirmed_at', now()->getTimestamp());
        $this->audit->record('auth.identity_confirmed', $user, ['method' => 'passkey'], $user);

        return app(PasswordConfirmedResponse::class);
    }
}

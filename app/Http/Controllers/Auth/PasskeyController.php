<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Auth;

use App\Audit\AuditLog;
use App\Auth\Passkeys\Passkeys;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Contracts\PasswordConfirmedResponse;

/** Signing in with a passkey instead of password and code, and confirming who one is with it (S-1802). */
class PasskeyController extends Controller
{
    public function __construct(private readonly Passkeys $passkeys, private readonly AuditLog $audit) {}

    public function options(Request $request): JsonResponse
    {
        return new JsonResponse($this->passkeys->ask($request, 'sign_in'));
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $this->passkeys->verify($request, 'sign_in');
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
        $user = $this->passkeys->verify($request, 'confirm', $this->currentUser($request));
        $request->session()->put('auth.password_confirmed_at', now()->getTimestamp());
        $this->audit->record('auth.identity_confirmed', $user, ['method' => 'passkey'], $user);

        return app(PasswordConfirmedResponse::class);
    }
}

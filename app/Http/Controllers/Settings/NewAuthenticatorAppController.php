<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Settings;

use App\Auth\ConfirmedIdentity;
use App\Auth\Passkeys\Passkeys;
use App\Auth\TwoFactor\NewAuthenticatorApp;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Moves the signed-in user's two-factor sign-in to a new phone (BL-077).
 */
class NewAuthenticatorAppController extends Controller
{
    public function __construct(private readonly NewAuthenticatorApp $newApp) {}

    /** Start: a code of the old app or a recovery code, in this request. */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->currentUser($request);
        abort_unless($user->hasEnabledTwoFactorAuthentication(), 403);
        $request->validate(['code' => ['bail', 'required', 'string', new ConfirmedIdentity]]);

        $this->newApp->start($user, $request->session());

        return back();
    }

    /** QR code and key of the new app, while it is being set up. */
    public function show(Request $request): JsonResponse
    {
        $user = $this->currentUser($request);
        $secret = $this->newApp->secret($user, $request->session());
        abort_if($secret === null, 404);

        return response()->json(['svg' => $this->newApp->qrCodeSvg($user, $secret), 'secretKey' => $secret]);
    }

    /** Finish: the first code of the new app. */
    public function update(Request $request): RedirectResponse
    {
        $user = $this->currentUser($request);
        $secret = $this->newApp->secret($user, $request->session());
        abort_if($secret === null, 404);
        $request->validate(['code' => ['bail', 'required', 'string']]);

        if (! $this->newApp->confirm($user, $request->session(), $secret, $request->string('code')->value())) {
            throw ValidationException::withMessages(['code' => __('core:two_factor.code_invalid')])
                ->errorBag('confirmTwoFactorAuthentication');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => Passkeys::remind(__('core:two_factor.replaced'), $user)]);

        return back();
    }
}

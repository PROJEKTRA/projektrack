<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Settings;

use App\Audit\AuditLog;
use App\Auth\Passkeys\Passkeys;
use App\Auth\Passkeys\UserPasskey;
use App\Auth\Sessions;
use App\Authorization\TwoFactorRequirement;
use App\Authorization\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    public function __construct(
        private readonly TwoFactorRequirement $requirement,
        private readonly AuditLog $audit,
        private readonly Sessions $sessions,
    ) {}

    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        // An account of a customer has the password and the second factor only (S-1970).
        $portal = $this->currentUser($request)->user_type === UserType::Portal;
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            // A temporary password an administrator set (QA-62).
            'passwordChangeRequired' => $this->currentUser($request)->must_change_password ? __('core:settings.security.password.change_required') : null,
            // Null when the session driver cannot count them (S-0903).
            'otherSessions' => $portal ? null : $this->sessions->countOthers($this->currentUser($request), $request->session()),
            // Each session with device and last activity, null as above (BL-006).
            'sessions' => $portal ? null : $this->sessions->list($this->currentUser($request), $request->session(), $request->userAgent(), $request->ip()),
            // Only what tells them apart (S-1802).
            'passkeys' => array_values(UserPasskey::query()->where('user_id', $this->currentUser($request)->id)->oldest()->get()
                ->map(fn (UserPasskey $p): array => ['id' => $p->id, 'name' => $p->name, 'address' => $p->address, 'copied' => $p->copied(), 'last_used_at' => $p->last_used_at?->toIso8601ZuluString()])->all()),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();
            $user = $this->currentUser($request);
            $required = $this->requirement->isRequired($user);

            $props['twoFactorEnabled'] = $user->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
            $props['twoFactorRequired'] = $required;
            $props['twoFactorNotices'] = [
                'required' => $required ? __('core:two_factor.required') : null,
                'shownOnce' => __('core:two_factor.recovery_codes_shown_once'),
                'hidden' => __('core:two_factor.recovery_codes_hidden', ['count' => count($user->recoveryCodes())]),
            ];
        }

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $this->currentUser($request);

        DB::transaction(function () use ($user, $request): void {
            $user->update(['password' => $request->password]);
            // An own password ends a temporary one an administrator set (QA-62).
            $user->forceFill(['must_change_password' => false])->save();
            $this->audit->record('auth.password_changed', $user);
        });

        // A new password ends every other session (S-0903).
        $this->sessions->endOthers($user, $request->session());

        Inertia::flash('toast', ['type' => 'success', 'message' => Passkeys::remind(__('core:flash.password_updated'), $user)]);

        return back();
    }
}

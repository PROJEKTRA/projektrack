<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Settings;

use App\Audit\AuditLog;
use App\Auth\Passkeys\Passkeys;
use App\Auth\Passkeys\UserPasskey;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The own passkeys (S-1802). */
class PasskeyController extends Controller
{
    public function __construct(private readonly Passkeys $passkeys, private readonly AuditLog $audit) {}

    /** First step: asks for a fresh confirmation, then the browser gets what it needs to make one. */
    public function start(Request $request): RedirectResponse
    {
        Inertia::flash('passkey', $this->passkeys->askToRegister($request, $this->currentUser($request), $this->name($request)));

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $this->passkeys->register($request, $this->currentUser($request));
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:passkeys.registered')]);

        return back();
    }

    public function update(Request $request, string $key): RedirectResponse
    {
        $own = $this->own($request, $key);
        $before = $own->name;
        $own->update(['name' => $this->name($request)]);
        $user = $this->currentUser($request);
        $this->audit->record('auth.passkey_renamed', $user, ['from' => $before, 'to' => $own->name], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:passkeys.renamed')]);

        return back();
    }

    public function destroy(Request $request, string $key): RedirectResponse
    {
        $own = $this->own($request, $key);
        $own->delete();
        $user = $this->currentUser($request);
        $this->audit->record('auth.passkey_removed', $user, ['name' => $own->name, 'address' => $own->address], $user);
        $this->passkeys->tell($user, $own, 'removed');
        Inertia::flash('toast', ['type' => 'success', 'message' => __('core:passkeys.removed')]);

        return back();
    }

    private function own(Request $request, string $key): UserPasskey
    {
        return UserPasskey::query()->where('user_id', $this->currentUser($request)->id)->findOrFail($key);
    }

    private function name(Request $request): string
    {
        /** @var array{name: string} $valid */
        $valid = $request->validate(['name' => ['required', 'string', 'max:80']]);

        return $valid['name'];
    }
}

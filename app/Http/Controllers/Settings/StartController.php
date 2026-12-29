<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Http\Controllers\Settings;

use App\Audit\AuditLog;
use App\Concerns\ProfileValidationRules;
use App\Http\Controllers\Controller;
use App\I18n\Formats;
use App\I18n\TenantLanguages;
use App\Tenancy\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** The first page of an invited person (S-1790): what the profile page holds, asked once. */
class StartController extends Controller
{
    use ProfileValidationRules;

    public function edit(Request $request, Formats $formats, TenantLanguages $languages, TenantContext $tenant): Response|RedirectResponse
    {
        $user = $this->currentUser($request);
        if (! $user->asks_profile) {
            return to_route('dashboard');
        }

        return Inertia::render('auth/Start', [
            'personName' => $user->name,
            'locales' => $languages->options(),
            'timezones' => $formats->timezones(),
            'tenantTimezone' => $tenant->current()->timezone,
        ]);
    }

    public function update(Request $request, AuditLog $audit): RedirectResponse
    {
        $user = $this->currentUser($request);
        /** @var array<string, mixed> $data */
        $data = $request->validate(Arr::only($this->profileRules($user->id), ['name', 'locale', 'timezone']));
        $user->fill($data);
        // Field names only, never the values.
        $changed = array_keys($user->getDirty());
        DB::transaction(function () use ($user, $changed, $audit): void {
            $user->forceFill(['asks_profile' => false])->save();
            if ($changed !== []) {
                $audit->record('users.profile_updated', $user, ['fields' => $changed]);
            }
        });

        return redirect()->intended(route('dashboard'));
    }

    public function skip(Request $request): RedirectResponse
    {
        $this->currentUser($request)->forceFill(['asks_profile' => false])->save();

        return redirect()->intended(route('dashboard'));
    }
}

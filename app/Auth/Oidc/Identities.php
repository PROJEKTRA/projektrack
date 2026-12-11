<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Oidc;

use App\Audit\AuditLog;
use App\Models\User;
use App\Notifications\AccountConnected;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Accounts elsewhere that sign in as a person here (PRD-INT-06). Only the
 * person makes the connection, while signed in: an address a provider names is
 * never enough, or whoever runs a provider could be anybody.
 */
final class Identities
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param string $subject the name of the account at the provider */
    public function find(IdentityProvider $provider, string $subject): ?User
    {
        $known = UserIdentity::query()->where('provider_id', $provider->id)->where('subject', hash('sha256', $subject))->first();
        $user = $known === null ? null : User::query()->find($known->user_id);
        if ($known === null || $user === null || $user->deactivated_at !== null) {
            return null;
        }
        $known->update(['used_at' => now()]);

        return $user;
    }

    /** @param string $subject the name of the account at the provider */
    public function connect(IdentityProvider $provider, string $subject, User $user): void
    {
        $subject = hash('sha256', $subject);
        DB::transaction(function () use ($provider, $subject, $user): void {
            $taken = UserIdentity::query()->where('provider_id', $provider->id)->where('subject', $subject)->lockForUpdate()->first();
            if ($taken !== null && $taken->user_id !== $user->id) {
                throw ValidationException::withMessages(['provider' => __('core:sso.taken')]);
            }
            UserIdentity::query()->updateOrCreate(['provider_id' => $provider->id, 'user_id' => $user->id], ['subject' => $subject, 'used_at' => now()]);
            $this->audit->record('sso.connected', $user, ['provider' => $provider->name], $user);
        });
        $user->notify(new AccountConnected($provider->name));
    }

    public function disconnect(string $identity, User $user): void
    {
        $found = UserIdentity::query()->where('user_id', $user->id)->findOrFail($identity);
        $this->audit->record('sso.disconnected', $user, ['provider' => IdentityProvider::query()->find($found->provider_id)->name ?? ''], $user);
        $found->delete();
    }
}

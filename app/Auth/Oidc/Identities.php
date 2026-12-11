<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth\Oidc;

use App\Audit\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Whose account it is. Nobody gets an account by signing in elsewhere: an
 * administrator invites people, and a person the provider names is found by
 * the account they connected, or the first time by their checked address.
 */
final class Identities
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @param array{subject: string, email: string|null} $identity */
    public function find(IdentityProvider $provider, array $identity): ?User
    {
        $known = UserIdentity::query()->where('provider_id', $provider->id)->where('subject', hash('sha256', $identity['subject']))->first();
        $user = $known === null ? $this->byAddress($provider, $identity) : User::query()->find($known->user_id);
        if ($user === null || $user->deactivated_at !== null) {
            return null;
        }
        $known?->update(['used_at' => now()]);

        return $user;
    }

    /** @param array{subject: string, email: string|null} $identity */
    public function connect(IdentityProvider $provider, array $identity, User $user): void
    {
        $subject = hash('sha256', $identity['subject']);
        DB::transaction(function () use ($provider, $subject, $user): void {
            $taken = UserIdentity::query()->where('provider_id', $provider->id)->where('subject', $subject)->lockForUpdate()->first();
            if ($taken !== null && $taken->user_id !== $user->id) {
                throw ValidationException::withMessages(['provider' => __('core:sso.taken')]);
            }
            UserIdentity::query()->updateOrCreate(['provider_id' => $provider->id, 'user_id' => $user->id], ['subject' => $subject, 'used_at' => now()]);
            $this->audit->record('sso.connected', $user, ['provider' => $provider->name], $user);
        });
    }

    public function disconnect(string $identity, User $user): void
    {
        $found = UserIdentity::query()->where('user_id', $user->id)->findOrFail($identity);
        $this->audit->record('sso.disconnected', $user, ['provider' => IdentityProvider::query()->find($found->provider_id)->name ?? ''], $user);
        $found->delete();
    }

    /** @param array{subject: string, email: string|null} $identity */
    private function byAddress(IdentityProvider $provider, array $identity): ?User
    {
        if ($identity['email'] === null) {
            return null;
        }
        $user = User::query()->where('email', $identity['email'])->whereNull('deactivated_at')->first();
        // Collations may match variants of an address; only the exact one counts.
        // Whoever is connected to another account there is not found by address.
        if ($user === null || ! hash_equals(Str::lower($user->email), $identity['email'])
            || UserIdentity::query()->where('provider_id', $provider->id)->where('user_id', $user->id)->exists()) {
            return null;
        }
        if ($user->email_verified_at === null) {
            $user->forceFill(['email_verified_at' => now()])->save();
        }
        $this->connect($provider, $identity, $user);

        return $user;
    }
}

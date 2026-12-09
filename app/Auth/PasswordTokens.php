<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The open password links of an account: invitations (7 days) and password
 * resets (60 minutes). Each broker deletes only its own token, so a link of
 * the other kind would outlive a new password (SEC-40, SEC-41).
 */
final class PasswordTokens
{
    /** Tables of the brokers in config/auth.php, with their minutes. */
    private const array TABLES = ['users' => 'password_reset_tokens', 'invites' => 'invitation_tokens'];

    /** End every open link of the account, also of its former address. */
    public function forget(User $user, string ...$emails): void
    {
        $emails = array_values(array_unique([$user->email, ...$emails]));
        foreach (self::TABLES as $table) {
            DB::table($table)->where('tenant_id', $user->tenant_id)->whereIn('email', $emails)->delete();
        }
    }

    public function invitationOpen(User $user): bool
    {
        return DB::table(self::TABLES['invites'])->where('tenant_id', $user->tenant_id)->where('email', $user->email)->exists();
    }

    /**
     * Delete links past their time in every tenant, so addresses are not kept
     * longer than needed (SEC-44). Expired links are refused anyway.
     *
     * @return array<string, int> deleted rows per table
     */
    public function pruneExpired(): array
    {
        $deleted = [];
        foreach (self::TABLES as $broker => $table) {
            $minutes = config()->integer("auth.passwords.{$broker}.expire", 60);
            $deleted[$table] = DB::table($table)->where('created_at', '<', now()->subMinutes($minutes))->delete();
        }

        return $deleted;
    }
}

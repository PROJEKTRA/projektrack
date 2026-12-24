<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\DataReset;

use App\Authorization\UserType;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Who may reset the data of a company (S-1743): one active administrator with a second factor, named by
 * the operator on the server. It can not be handed on, and it ends when the account changes hands.
 */
final class DataResetRight
{
    public function __construct(private readonly TenantContext $tenant) {}

    /** Whether the person could be given the right at all. */
    public function fits(User $user): bool
    {
        return $user->tenant_id === $this->tenant->current()->id && $user->deactivated_at === null && ! in_array($user->user_type, [UserType::Portal, UserType::Service], true)
            && $user->hasEnabledTwoFactorAuthentication() && in_array($user->id, DataAreas::administrators(), true);
    }

    public function give(User $user): void
    {
        DB::table('data_reset_grants')->updateOrInsert(['tenant_id' => $this->tenant->current()->id], ['user_id' => $user->id, 'fingerprint' => self::fingerprint($user), 'granted_at' => now()]);
    }

    /** @return bool whether there was one to take */
    public function take(): bool
    {
        return DB::table('data_reset_grants')->where('tenant_id', $this->tenant->current()->id)->delete() > 0;
    }

    public function allows(User $user): bool
    {
        return $this->fits($user)
            && DB::table('data_reset_grants')->where('tenant_id', $this->tenant->current()->id)->where('user_id', $user->id)->where('fingerprint', self::fingerprint($user))->exists();
    }

    private static function fingerprint(User $user): string
    {
        $of = static fn (string $name): string => is_string($value = $user->getRawOriginal($name)) ? $value : '';

        return hash('sha256', $of('password')."\x1f".$of('email')."\x1f".$of('two_factor_secret'));
    }
}

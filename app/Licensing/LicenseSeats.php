<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Licensing;

use App\Authorization\UserType;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Users of every tenant, as ADR-0003 section 2 counts them. Deactivated users are
 * not billed (BL-029, BL-033), nor are those of workspaces that get nothing from
 * the license because companies opened them themselves (S-1776).
 */
final class LicenseSeats
{
    public function used(UserType $type): int
    {
        return DB::table('users')->where('user_type', $type->value)->whereNull('deactivated_at')
            ->whereNotIn('tenant_id', Tenant::query()->whereNotNull('max_users')->select('id'))->count();
    }
}

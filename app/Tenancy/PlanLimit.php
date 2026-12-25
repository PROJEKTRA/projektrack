<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Tenancy;

use App\Authorization\UserType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** How many people a workspace holds: the free plan of a sign-up (S-1776). */
final class PlanLimit
{
    public function __construct(private readonly TenantContext $tenants) {}

    /**
     * Call it in the transaction that adds a person: the lock keeps two from taking the last place.
     *
     * @throws ValidationException
     */
    public function ensureRoom(string $field = 'email'): void
    {
        $limit = Tenant::query()->whereKey($this->tenants->id())->lockForUpdate()->firstOrFail()->max_users;
        // Clients who only see a shared project are not counted.
        if ($limit !== null && User::query()->whereNull('deactivated_at')->where('user_type', '!=', UserType::Portal)->count() >= $limit) {
            throw ValidationException::withMessages([$field => __('core:users.plan_full', ['count' => $limit])]);
        }
    }
}

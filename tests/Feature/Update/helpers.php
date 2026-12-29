<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;

/** An administrator of the company that operates the installation. */
function updateOperator(string $locale = 'en'): User
{
    $admin = User::factory()->withTwoFactor()->create(['locale' => $locale]);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());

    return $admin;
}

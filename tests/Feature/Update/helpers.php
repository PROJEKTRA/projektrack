<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\User;

/**
 * On PostgreSQL the page offers no update, and the check ends with that. What else it says is the same on every
 * database, so these tests look at it as if another one were set; the refusal has a test of its own.
 */
function asideFromPostgresql(): void
{
    $driver = 'database.connections.'.config()->string('database.default').'.driver';
    if (config($driver) === 'pgsql') {
        config([$driver => 'mysql']);
    }
}

/** An administrator of the company that operates the installation. */
function updateOperator(string $locale = 'en'): User
{
    $admin = User::factory()->withTwoFactor()->create(['locale' => $locale]);
    app(RoleManager::class)->assign($admin, Role::query()->where('key', 'admin')->firstOrFail());

    return $admin;
}

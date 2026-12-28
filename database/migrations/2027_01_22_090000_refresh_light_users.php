<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Authorization\UserType;
use App\Models\User;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;

/*
 * Starting a rule by hand joined the Light set: every member of a project may do it, which made
 * a Full user of everybody. The kind of each role and person is derived anew, once.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('users.light_rules_by_hand', function (): ?array {
            $full = fn (): int => User::query()->where('user_type', UserType::Full)->count();
            $before = $full();
            app(RoleManager::class)->refreshAllTypes();
            $light = $before - $full();

            return $light === 0 ? null : ['now_light' => $light];
        });
    }

    public function down(): void
    {
        // Derived again with the next change of a role or a team.
    }
};

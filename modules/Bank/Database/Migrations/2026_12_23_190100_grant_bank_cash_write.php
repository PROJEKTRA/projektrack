<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * S-1733 brought the right bank.cash.write. Module defaults are granted only when a tenant enables a
 * module for the first time, so tenants that already work with the bank get it here, once: the system
 * roles admin and controller, each only while it still matches payments. A revoke afterwards stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('bank.cash.write', function (): ?array {
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('template_key', ['admin', 'controller'])->where('is_system', true)->orderBy('key')->get() as $role) {
                if (DB::table('role_permissions')->where('role_id', $role->id)->where('permission_key', 'bank.match')->exists()) {
                    $manager->grant($role, ['bank.cash.write']);
                    $granted[] = $role->key;
                }
            }

            return $granted === [] ? null : ['granted' => $granted];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
    }
};

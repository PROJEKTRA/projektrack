<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\TenantModule;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * BL-038 brought the right rates.override_entry. Module defaults are granted only
 * when a tenant enables a module for the first time, so tenants that had rates
 * before get it here, once: the system roles admin and controller, each only
 * while it still manages rates. A revoke afterwards stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('rates.override_entry', function (): ?array {
            if (! TenantModule::query()->where('module_key', 'rates')->exists()) {
                return null;
            }
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('template_key', ['admin', 'controller'])->where('is_system', true)->orderBy('key')->get() as $role) {
                if (DB::table('role_permissions')->where('role_id', $role->id)->where('permission_key', 'rates.manage')->exists()) {
                    $manager->grant($role, ['rates.override_entry']);
                    $granted[] = $role->key;
                }
            }

            return ['granted' => $granted];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
    }
};

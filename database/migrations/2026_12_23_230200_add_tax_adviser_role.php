<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\PermissionCatalog;
use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\TenantModule;
use App\Support\Lists;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;

/*
 * S-1737 brought the role of the tax adviser. New companies get it from the role templates; those
 * that exist already get it here, once, with the rights to view that the modules they have used
 * suggest for it. No person receives it, and what an administrator changes later stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('role.tax_adviser', function (): ?array {
            if (Role::query()->where('key', 'tax_adviser')->exists()) {
                return null;
            }
            $role = Role::query()->create(['key' => 'tax_adviser', 'name_string' => 'core:roles.tax_adviser', 'template_key' => 'tax_adviser', 'is_system' => true, 'is_portal' => false, 'requires_two_factor' => true]);
            $catalog = app(PermissionCatalog::class);
            $granted = [];
            foreach (Lists::strings(TenantModule::query()->orderBy('module_key')->pluck('module_key')) as $module) {
                array_push($granted, ...($catalog->roleDefaults($module)['tax_adviser'] ?? []));
            }
            if ($granted !== []) {
                app(RoleManager::class)->grant($role, $granted);
            }

            return ['role' => 'tax_adviser', 'granted' => $granted];
        });
    }

    public function down(): void
    {
        // The role stays: people may hold it.
    }
};

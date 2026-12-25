<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\PermissionCatalog;
use App\Authorization\RoleManager;
use App\Authorization\RoleTemplates;
use App\Models\Role;
use App\Models\TenantModule;
use App\Support\Lists;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;

/*
 * S-1785 brought the roles service agent and product owner. New companies get them from the role
 * templates; those that exist already get them here, once, with what the modules they have used
 * suggest. Nobody receives them, and what an administrator changes later stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['service_agent', 'product_owner'] as $key) {
            TenantUpgrades::run("role.{$key}", function () use ($key): ?array {
                if (Role::query()->where('key', $key)->exists()) {
                    return null;
                }
                [$granted, $twoFactor] = RoleTemplates::ROLES[$key];
                $role = Role::query()->create(['key' => $key, 'name_string' => "core:roles.{$key}", 'template_key' => $key, 'is_system' => true, 'is_portal' => false, 'requires_two_factor' => $twoFactor]);
                $catalog = app(PermissionCatalog::class);
                foreach (Lists::strings(TenantModule::query()->orderBy('module_key')->pluck('module_key')) as $module) {
                    array_push($granted, ...($catalog->roleDefaults($module)[$key] ?? []));
                }
                app(RoleManager::class)->grant($role, $granted);

                return ['role' => $key, 'granted' => $granted];
            });
        }
    }

    public function down(): void
    {
        // The roles stay: people may hold them.
    }
};

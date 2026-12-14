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
 * GS-01 brought the right crm.prospects.create. Module defaults are granted
 * only when a tenant enables a module for the first time, so existing tenants
 * get it here, once: the system roles admin, controller and project_lead, each
 * only while it still sees customers. A revoke afterwards stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('crm.prospects.create', function (): ?array {
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('template_key', ['admin', 'controller', 'project_lead'])->where('is_system', true)->orderBy('key')->get() as $role) {
                if (DB::table('role_permissions')->where('role_id', $role->id)->where('permission_key', 'crm.view')->exists()) {
                    $manager->grant($role, ['crm.prospects.create']);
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

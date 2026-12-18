<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\TenantModule;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * BL-060 brought projects.reports.manage and projects.reports.approve. Module
 * defaults are granted only when a tenant enables a module for the first time,
 * so tenants that had projects before get them here, once: the system roles
 * admin and controller and the system project role project_lead, each only
 * while it still manages projects. A revoke afterwards stays.
 */
return new class extends Migration
{
    private const array RIGHTS = ['projects.reports.manage', 'projects.reports.approve'];

    public function up(): void
    {
        TenantUpgrades::run('projects.reports', function (): ?array {
            if (! TenantModule::query()->where('module_key', 'projects')->exists()) {
                return null;
            }
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('template_key', ['admin', 'controller'])->where('is_system', true)->orderBy('key')->get() as $role) {
                if (DB::table('role_permissions')->where('role_id', $role->id)->where('permission_key', 'projects.manage')->exists()) {
                    $manager->grant($role, self::RIGHTS);
                    $granted[] = $role->key;
                }
            }
            $lead = ProjectRole::query()->where('key', 'project_lead')->where('is_system', true)->first();
            if ($lead !== null && DB::table('project_role_permissions')->where('project_role_id', $lead->id)->where('permission_key', 'projects.manage')->exists()) {
                $manager->grantInProject($lead, self::RIGHTS);
                $granted[] = 'project:'.$lead->key;
            }

            return ['granted' => $granted];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
    }
};

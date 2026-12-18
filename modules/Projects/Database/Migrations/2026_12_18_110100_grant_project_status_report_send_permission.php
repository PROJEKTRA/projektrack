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
 * BL-060 brought projects.reports.send, the right to mail an approved status
 * report to the contacts of the customer. Module defaults are granted only when
 * a tenant enables a module for the first time, so tenants that had projects
 * before get it here, once: the system roles admin and controller and the system
 * project role project_lead, as the module defaults, each only while it still
 * holds projects.reports.approve. Custom roles are left to an administrator. A
 * revoke afterwards stays.
 */
return new class extends Migration
{
    private const string RIGHT = 'projects.reports.send';

    public function up(): void
    {
        TenantUpgrades::run('projects.reports.send', function (): ?array {
            if (! TenantModule::query()->where('module_key', 'projects')->exists()) {
                return null;
            }
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('template_key', ['admin', 'controller'])->where('is_system', true)->whereIn('id', DB::table('role_permissions')->where('permission_key', 'projects.reports.approve')->select('role_id'))->orderBy('key')->get() as $role) {
                $manager->grant($role, [self::RIGHT]);
                $granted[] = $role->key;
            }
            foreach (ProjectRole::query()->where('key', 'project_lead')->where('is_system', true)->whereIn('id', DB::table('project_role_permissions')->where('permission_key', 'projects.reports.approve')->select('project_role_id'))->orderBy('key')->get() as $role) {
                $manager->grantInProject($role, [self::RIGHT]);
                $granted[] = 'project:'.$role->key;
            }

            return ['granted' => $granted];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
    }
};

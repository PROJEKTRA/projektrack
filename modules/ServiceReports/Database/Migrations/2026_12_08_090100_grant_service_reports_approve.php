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
 * S-0957 brought the right service_reports.approve. Module defaults are granted
 * only when a tenant enables a module for the first time, so tenants that had
 * service reports before get it here, once: the system roles admin and
 * controller and the system project role project_lead, each only while it
 * still generates reports. A revoke afterwards stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('service_reports.approve', function (): ?array {
            if (! TenantModule::query()->where('module_key', 'service_reports')->exists()) {
                return null;
            }
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('template_key', ['admin', 'controller'])->where('is_system', true)->orderBy('key')->get() as $role) {
                if (DB::table('role_permissions')->where('role_id', $role->id)->where('permission_key', 'service_reports.generate')->exists()) {
                    $manager->grant($role, ['service_reports.approve']);
                    $granted[] = $role->key;
                }
            }
            $lead = ProjectRole::query()->where('key', 'project_lead')->where('is_system', true)->first();
            if ($lead !== null && DB::table('project_role_permissions')->where('project_role_id', $lead->id)->where('permission_key', 'service_reports.generate')->exists()) {
                $manager->grantInProject($lead, ['service_reports.approve']);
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

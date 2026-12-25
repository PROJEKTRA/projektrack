<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Models\ProjectRole;
use App\Models\Role;
use App\Models\TenantModule;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * S-1779: rules that send mails or call other systems need automation_pro.send. Whoever may manage rules could do
 * so before and gets it here, once, so that no rule stops with the update. A revoke afterwards stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('automation_pro.send', function (): ?array {
            if (! TenantModule::query()->where('module_key', 'automation_pro')->exists()) {
                return null;
            }
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('id', DB::table('role_permissions')->where('permission_key', 'automation.manage')->select('role_id'))->orderBy('key')->get() as $role) {
                $manager->grant($role, ['automation_pro.send']);
                $granted[] = $role->key;
            }
            foreach (ProjectRole::query()->whereIn('id', DB::table('project_role_permissions')->where('permission_key', 'automation.manage')->select('project_role_id'))->orderBy('key')->get() as $role) {
                $manager->grantInProject($role, ['automation_pro.send']);
                $granted[] = 'project:'.$role->key;
            }

            return $granted === [] ? null : ['granted' => $granted];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
    }
};

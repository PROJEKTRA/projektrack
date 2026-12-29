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
 * S-1890: the new right to approve goes once to the roles that get it in a new company. It does nothing until
 * the company sets an amount. A revoke afterwards stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('quotes.approve', function (): ?array {
            if (! TenantModule::query()->where('module_key', 'quotes')->exists()) {
                return null;
            }
            $granted = [];
            foreach (Role::query()->whereIn('key', ['admin', 'controller'])->whereIn('id', DB::table('role_permissions')->where('permission_key', 'quotes.view')->select('role_id'))->orderBy('key')->get() as $role) {
                app(RoleManager::class)->grant($role, ['quotes.approve']);
                $granted[] = $role->key;
            }

            return $granted === [] ? null : ['granted' => $granted];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
    }
};

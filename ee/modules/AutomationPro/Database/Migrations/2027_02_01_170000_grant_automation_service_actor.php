<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * Proprietary. Not part of the Community Edition.
 */

use App\Authorization\RoleManager;
use App\Models\Role;
use App\Models\TenantModule;
use App\Tenancy\TenantUpgrades;
use Illuminate\Database\Migrations\Migration;

/*
 * S-2006: the new right to use service accounts goes once to the administrators, as in a new company. A revoke
 * afterwards stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        TenantUpgrades::run('automation_pro.service_actor', function (): ?array {
            $role = TenantModule::query()->where('module_key', 'automation_pro')->exists() ? Role::query()->where('key', Role::ADMIN)->first() : null;
            if ($role === null) {
                return null;
            }
            app(RoleManager::class)->grant($role, ['automation_pro.service_actor.manage']);

            return ['granted' => [$role->key]];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
    }
};

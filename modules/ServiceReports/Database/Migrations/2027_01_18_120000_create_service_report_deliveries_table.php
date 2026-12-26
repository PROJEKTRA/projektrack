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
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * S-1837: which report went to which address, and when. One mail holds all
 * reports of a customer, so its rows share "mail_id". The right to send goes
 * once to the system roles that approve reports; a revoke afterwards stays.
 */
return new class extends Migration
{
    private const string RIGHT = 'service_reports.send';

    public function up(): void
    {
        // A schema change is not undone on MySQL: after a failure further down, a second run starts here again.
        if (! Schema::hasTable('service_report_deliveries')) {
            Schema::create('service_report_deliveries', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
                $table->ulid('mail_id');
                $table->foreignUlid('service_report_id');
                $table->string('recipient', 254);
                $table->string('status', 16);
                $table->foreignUlid('sent_by');
                $table->timestamps();

                // Not unique: erased addresses of one mail become the same.
                $table->index(['tenant_id', 'mail_id'], 'sr_deliveries_mail_index');
                $table->index(['tenant_id', 'service_report_id'], 'sr_deliveries_report_index');
                $table->foreign(['tenant_id', 'service_report_id'], 'sr_deliveries_report_foreign')->references(['tenant_id', 'id'])->on('service_reports')->cascadeOnDelete();
                $table->foreign(['tenant_id', 'sent_by'], 'sr_deliveries_sent_by_foreign')->references(['tenant_id', 'id'])->on('users')->restrictOnDelete();
            });
        }

        TenantUpgrades::run(self::RIGHT, function (): ?array {
            if (! TenantModule::query()->where('module_key', 'service_reports')->exists()) {
                return null;
            }
            $manager = app(RoleManager::class);
            $granted = [];
            foreach (Role::query()->whereIn('template_key', ['admin', 'controller'])->where('is_system', true)->whereIn('id', DB::table('role_permissions')->where('permission_key', 'service_reports.approve')->select('role_id'))->orderBy('key')->get() as $role) {
                $manager->grant($role, [self::RIGHT]);
                $granted[] = $role->key;
            }
            foreach (ProjectRole::query()->where('key', 'project_lead')->where('is_system', true)->whereIn('id', DB::table('project_role_permissions')->where('permission_key', 'service_reports.approve')->select('project_role_id'))->get() as $role) {
                $manager->grantInProject($role, [self::RIGHT]);
                $granted[] = 'project:'.$role->key;
            }

            return ['granted' => $granted];
        });
    }

    public function down(): void
    {
        // Grants stay; an administrator revokes them in the roles.
        Schema::dropIfExists('service_report_deliveries');
    }
};

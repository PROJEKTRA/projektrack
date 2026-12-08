<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Tenancy;

use App\Audit\AuditLog;
use App\Models\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A data upgrade that runs once per tenant, in the context of the tenant, when
 * an update migrates the database. Each tenant keeps a mark of the step, so it
 * never runs twice and what an administrator changes later stays as it is.
 * Runs on plain hosting, as part of "php artisan migrate".
 */
final class TenantUpgrades
{
    /**
     * @param  Closure(): (array<string, mixed>|null)  $apply  the upgrade of the current tenant; what it did for the audit log, or null when nothing applied
     */
    public static function run(string $step, Closure $apply): void
    {
        $context = app(TenantContext::class);
        foreach (Tenant::query()->orderBy('id')->get() as $tenant) {
            $context->run($tenant, function () use ($step, $apply, $tenant): void {
                DB::transaction(function () use ($step, $apply, $tenant): void {
                    if (DB::table('tenant_upgrades')->where('tenant_id', $tenant->id)->where('step', $step)->lockForUpdate()->exists()) {
                        return;
                    }
                    $done = $apply();
                    DB::table('tenant_upgrades')->insert(['id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'step' => $step, 'applied_at' => now()]);
                    if ($done !== null) {
                        app(AuditLog::class)->record('upgrade.applied', ['tenant_upgrades', $step], ['step' => $step, 'by' => 'upgrade', ...$done], null, $tenant->id);
                    }
                });
            });
        }
    }
}

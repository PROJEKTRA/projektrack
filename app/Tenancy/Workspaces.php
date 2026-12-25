<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace App\Tenancy;

use App\Audit\AuditLog;
use App\Authorization\RoleManager;
use App\I18n\Locales;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\User;
use App\Modules\Edition;
use App\Modules\ModuleRegistry;
use App\Modules\TenantModules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Opens a workspace with its address and first administrator: by the operator
 * (projektrack:tenant:create) or by the company itself (S-1776).
 */
final class Workspaces
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly RoleManager $roles,
        private readonly AuditLog $audit,
        private readonly ModuleRegistry $registry,
        private readonly TenantModules $modules,
    ) {}

    /**
     * @param  array{slug: string, name: string, domain: string, admin_email: string, admin_name: string, locale: string, country: string, currency: string, timezone: string}  $data
     * @param  array<string, string>  $origin  for the audit log
     * @param  int|null  $people  how many people it holds, null for no limit
     */
    public function open(array $data, array $origin, ?int $people = null): Tenant
    {
        return DB::transaction(function () use ($data, $origin, $people): Tenant {
            $tenant = Tenant::query()->create([
                'slug' => $data['slug'],
                'name' => $data['name'],
                'status' => 'active',
                'country_code' => $data['country'],
                'default_locale' => Locales::normalize($data['locale']),
                'base_currency' => $data['currency'],
                'timezone' => $data['timezone'],
                'region' => 'eu',
                'edition' => 'community',
                'max_users' => $people,
            ]);

            $this->context->run($tenant, function () use ($data, $origin): void {
                TenantDomain::query()->create([
                    'host' => $data['domain'],
                    'kind' => 'custom',
                    'is_primary' => true,
                    'verified_at' => now(),
                ]);

                // No usable password: the administrator sets one through the setup
                // link, which only reaches this address, so the address counts as verified.
                $admin = User::query()->forceCreate([
                    'name' => $data['admin_name'],
                    'email' => $data['admin_email'],
                    'password' => Hash::make(Str::random(64)),
                    'email_verified_at' => now(),
                ]);

                $this->roles->assign($admin, Role::query()->where('key', Role::ADMIN)->firstOrFail());

                // A new company starts with every Community module switched on.
                foreach ($this->registry->all() as $key => $manifest) {
                    if ($manifest->edition === Edition::Community) {
                        $this->modules->enable($key, $admin);
                    }
                }
                $this->audit->record('tenant.created', $admin, $origin);
            });

            return $tenant;
        });
    }
}

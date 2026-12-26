<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

namespace Database\Seeders;

use App\Models\User;
use App\Tenancy\TenantScope;
use Illuminate\Database\Seeder;

/** The data of the pictures in the documentation: those of the browser tests, with a person per language. */
class DocsSeeder extends Seeder
{
    public function run(): void
    {
        $this->call(E2eSeeder::class);
        foreach (['flow' => 'en', 'boss' => 'de', 'projects' => 'en', 'users' => 'en', 'crm' => 'de', 'audit' => 'de'] as $key => $locale) {
            User::withoutGlobalScope(TenantScope::class)->where('email', E2eSeeder::USERS[$key]['email'])->update(['locale' => $locale]);
        }
        // The people of the tutorials (tests/docs/tutorials.spec.ts) stand in the pictures by a name.
        foreach (['invoices' => 'Amra Primjer', 'reports' => 'Tarik Primjer', 'projects' => 'Emma Example', 'users' => 'Noah Example', 'crm' => 'Lena Beispiel', 'audit' => 'Jonas Beispiel'] as $key => $name) {
            User::withoutGlobalScope(TenantScope::class)->where('email', E2eSeeder::USERS[$key]['email'])->update(['name' => $name]);
        }
    }
}

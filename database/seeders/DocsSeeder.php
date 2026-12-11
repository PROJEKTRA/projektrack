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
        foreach (['flow' => 'en', 'boss' => 'de'] as $key => $locale) {
            User::withoutGlobalScope(TenantScope::class)->where('email', E2eSeeder::USERS[$key]['email'])->update(['locale' => $locale]);
        }
    }
}

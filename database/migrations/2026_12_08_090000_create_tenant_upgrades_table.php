<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Data upgrades that run once per tenant during the update (App\Tenancy\TenantUpgrades).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_upgrades', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('step', 64);
            $table->timestamp('applied_at');

            $table->unique(['tenant_id', 'step']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_upgrades');
    }
};

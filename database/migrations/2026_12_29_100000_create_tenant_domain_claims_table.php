<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1777: addresses an organization has entered and not proved yet. In a table of their own: tenant_domains
 * holds only what is proved, and an entry without a proof keeps nobody else from the same address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_domain_claims', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('host');
            $table->char('token', 40);
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'host']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_domain_claims');
    }
};

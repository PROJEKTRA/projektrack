<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * S-1836: rounding and the minimum of a client, and contracts that follow it (null). Contracts from
 * before keep the values they have.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_roundings', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('company_id');
            // Null: as the company.
            $table->unsignedSmallInteger('rounding_minutes')->nullable();
            $table->unsignedSmallInteger('minimum_minutes')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'company_id']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->cascadeOnDelete();
        });
        Schema::table('contracts', function (Blueprint $table): void {
            $table->unsignedSmallInteger('rounding_minutes')->nullable()->default(null)->change();
            $table->unsignedSmallInteger('minimum_minutes')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_roundings');
    }
};

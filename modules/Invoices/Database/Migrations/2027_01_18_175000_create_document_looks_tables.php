<?php

/*
 * Copyright (c) PROJEKTRA IT SAVJETOVANJE d.o.o. Travnik (PROJEKTRA IT Consulting), projektra.net
 * SPDX-License-Identifier: AGPL-3.0-only
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* S-1853: looks with a name, and which customers have one. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_looks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('options');
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'name']);
        });
        Schema::create('customer_looks', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('company_id');
            $table->foreignUlid('document_look_id');
            $table->timestamps();

            $table->unique(['tenant_id', 'company_id']);
            $table->foreign(['tenant_id', 'company_id'])->references(['tenant_id', 'id'])->on('companies')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'document_look_id'])->references(['tenant_id', 'id'])->on('document_looks')->cascadeOnDelete();
        });
        // Of a draft; one that was deleted no longer counts.
        Schema::table('invoices', fn (Blueprint $table) => $table->ulid('document_look_id')->nullable());
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('document_look_id'));
        Schema::dropIfExists('customer_looks');
        Schema::dropIfExists('document_looks');
    }
};
